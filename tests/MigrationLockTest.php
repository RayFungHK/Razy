<?php

declare(strict_types=1);

namespace Razy\Tests;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\Driver;
use Razy\Database\MigrationLock;
use Razy\Database\MigrationManager;
use Razy\Exception\DatabaseException;
use Razy\Exception\QueryException;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * RZ-MIGRATE-LOCK: driver-aware runner locking in MigrationManager.
 *
 * Covers SQLite file-backed cross-process contention, in-memory SQLite
 * re-entrancy guards, release-in-finally on failure, scope isolation,
 * timeout validation, PostgreSQL & MySQL/MariaDB SQL lock lifecycles,
 * live dual-connection PostgreSQL advisory lock contention (when
 * RAZY_TEST_PGSQL_HOST is configured), and CLI --lock-timeout validation.
 */
#[CoversNothing]
class MigrationLockTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach (\array_reverse($this->tempDirs) as $dir) {
            if (\is_dir($dir)) {
                $this->removeDirectory($dir);
            }
        }

        $this->tempDirs = [];
        parent::tearDown();
    }

    // ── Timeout configuration & validation ────────────────────────

    public function testDefaultLockTimeoutAndMutators(): void
    {
        $db = $this->memoryDb();
        $manager = new MigrationManager($db, 'vendor/a');

        $this->assertSame(30, MigrationManager::DEFAULT_LOCK_TIMEOUT);
        $this->assertSame(MigrationManager::DEFAULT_LOCK_TIMEOUT, $manager->getLockTimeout());

        $this->assertSame($manager, $manager->setLockTimeout(0));
        $this->assertSame(0, $manager->getLockTimeout());

        $this->assertSame($manager, $manager->setLockTimeout(15));
        $this->assertSame(15, $manager->getLockTimeout());

        $custom = new MigrationManager($db, 'vendor/a', lockTimeout: 7);
        $this->assertSame(7, $custom->getLockTimeout());
    }

    public function testConstructorRejectsNegativeLockTimeout(): void
    {
        $db = $this->memoryDb();

        $this->expectException(InvalidArgumentException::class);
        new MigrationManager($db, 'vendor/a', -1);
    }

    public function testSetLockTimeoutRejectsNegativeValue(): void
    {
        $db = $this->memoryDb();
        $manager = new MigrationManager($db, 'vendor/a');

        $this->expectException(InvalidArgumentException::class);
        $manager->setLockTimeout(-5);
    }

    // ── SQLite file-backed cross-process contention ───────────────

    public function testSqliteFileBackedCrossProcessLockContentionAndRelease(): void
    {
        $workDir = $this->makeTempDir('sqlite_xproc');
        $dbPath = $workDir . '/app.sqlite';
        $childMigDir = $workDir . '/child_migs';
        $parentMigDir = $workDir . '/parent_migs';
        \mkdir($childMigDir, 0o777, true);
        \mkdir($parentMigDir, 0o777, true);

        // Child migration signals LOCKED on stdout while holding the runner lock,
        // then waits for a line on stdin BEFORE taking SQLite's write lock so a different
        // scope can still migrate the same SQLite file concurrently without deadlocking.
        $this->writeMigration(
            $childMigDir,
            '2026_12_10_000001_ChildHold',
            'echo "LOCKED\n";' . "\n"
            . '        if (\function_exists(\'flush\')) { \flush(); }' . "\n"
            . '        \fgets(STDIN);' . "\n"
            . '        $schema->raw(\'CREATE TABLE lock_child (id INTEGER PRIMARY KEY)\');',
            '$schema->dropIfExists(\'lock_child\');',
        );

        $this->writeMigration(
            $parentMigDir,
            '2026_12_10_000002_ParentAfter',
            '$schema->raw(\'CREATE TABLE lock_parent (id INTEGER PRIMARY KEY)\');',
            '$schema->dropIfExists(\'lock_parent\');',
        );

        $workerScript = $workDir . '/hold_worker.php';
        $autoload = \var_export(SYSTEM_ROOT . '/vendor/autoload.php', true);
        $workerCode = <<<PHP
            <?php
            declare(strict_types=1);
            require {$autoload};
            \$db = new \\Razy\\Database('child_lock_db');
            \$db->connectWithDriver('sqlite', ['database' => \$argv[1]]);
            \$mgr = new \\Razy\\Database\\MigrationManager(\$db, \$argv[2]);
            \$mgr->addPath(\$argv[3]);
            \$mgr->migrate();
            echo "DONE\\n";
            PHP;
        \file_put_contents($workerScript, $workerCode);

        $proc = \proc_open(
            [PHP_BINARY, $workerScript, $dbPath, 'vendor/shared', $childMigDir],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );
        $this->assertIsResource($proc, 'failed to launch lock-holder child process');

        try {
            $ready = $this->readLineWithTimeout($pipes[1], 10.0);
            if ('LOCKED' !== \trim((string) $ready)) {
                \stream_set_blocking($pipes[2], false);
                $this->fail('child did not acquire lock: ' . (string) \stream_get_contents($pipes[2]));
            }

            $parentDb = $this->fileDb($dbPath);

            // Same scope with timeout 0 must fail fast with DatabaseException mentioning migration lock.
            $parentMgr = new MigrationManager($parentDb, 'vendor/shared', lockTimeout: 0);
            $parentMgr->addPath($childMigDir);
            $parentMgr->addPath($parentMigDir);

            try {
                $parentMgr->migrate();
                $this->fail('Expected DatabaseException while child holds runner lock');
            } catch (DatabaseException $e) {
                $this->assertStringContainsString('migration lock', \strtolower($e->getMessage()));
            }

            // rollback() and reset() must also respect the runner lock.
            foreach (['rollback', 'reset'] as $method) {
                try {
                    $parentMgr->{$method}();
                    $this->fail("Expected DatabaseException for {$method}() while child holds runner lock");
                } catch (DatabaseException $e) {
                    $this->assertStringContainsString('migration lock', \strtolower($e->getMessage()));
                }
            }

            // Different scope on the SAME SQLite file must NOT be blocked by vendor/shared.
            $otherMigDir = $workDir . '/other_migs';
            \mkdir($otherMigDir, 0o777, true);
            $this->writeMigration(
                $otherMigDir,
                '2026_12_10_000003_OtherScope',
                '$schema->raw(\'CREATE TABLE lock_other (id INTEGER PRIMARY KEY)\');',
                '$schema->dropIfExists(\'lock_other\');',
            );
            $otherMgr = new MigrationManager($parentDb, 'vendor/other', lockTimeout: 0);
            $otherMgr->addPath($otherMigDir);
            $this->assertSame(['2026_12_10_000003_OtherScope'], $otherMgr->migrate());

            // Signal child to release and exit.
            \fwrite($pipes[0], "GO\n");
            \fclose($pipes[0]);
            $pipes[0] = null;

            $done = $this->readLineWithTimeout($pipes[1], 10.0);
            if ('DONE' !== \trim((string) $done)) {
                \stream_set_blocking($pipes[2], false);
                $this->fail('child did not finish cleanly: ' . (string) \stream_get_contents($pipes[2]));
            }

            $stderr = (string) \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            $exitCode = \proc_close($proc);
            $proc = null;

            $this->assertSame(0, $exitCode, "child exited non-zero: {$stderr}");

            // Once released, parent acquires the lock and runs its migration cleanly.
            $applied = $parentMgr->migrate();
            $this->assertSame(['2026_12_10_000002_ParentAfter'], $applied);
        } finally {
            if (\is_resource($proc)) {
                if (isset($pipes[0]) && \is_resource($pipes[0])) {
                    @\fwrite($pipes[0], "GO\n");
                    @\fclose($pipes[0]);
                }
                if (isset($pipes[1]) && \is_resource($pipes[1])) {
                    @\fclose($pipes[1]);
                }
                if (isset($pipes[2]) && \is_resource($pipes[2])) {
                    @\fclose($pipes[2]);
                }
                @\proc_terminate($proc);
                @\proc_close($proc);
            }
        }
    }

    // ── Release in finally when up() throws ───────────────────────

    public function testLockIsReleasedInFinallyWhenMigrationThrowsOnFileSqlite(): void
    {
        $workDir = $this->makeTempDir('finally_file');
        $dbPath = $workDir . '/finally.sqlite';
        $migDir = $workDir . '/migs';
        \mkdir($migDir, 0o777, true);
        $flagFile = $workDir . '/fail_once.flag';
        \file_put_contents($flagFile, '1');

        $flagExport = \var_export($flagFile, true);
        $this->writeMigration(
            $migDir,
            '2026_12_10_010000_FailOnce',
            'if (\is_file(' . $flagExport . ')) {' . "\n"
            . '            \unlink(' . $flagExport . ');' . "\n"
            . '            throw new \RuntimeException(\'deliberate migration failure\');' . "\n"
            . '        }' . "\n"
            . '        $schema->raw(\'CREATE TABLE lock_recovered (id INTEGER PRIMARY KEY)\');',
            '$schema->dropIfExists(\'lock_recovered\');',
        );

        $db = $this->fileDb($dbPath);
        $manager = new MigrationManager($db, 'vendor/recover', lockTimeout: 0);
        $manager->addPath($migDir);

        try {
            $manager->migrate();
            $this->fail('Expected RuntimeException from failing up()');
        } catch (RuntimeException $e) {
            $this->assertSame('deliberate migration failure', $e->getMessage());
        }

        // Lock must have been released in finally -> second migrate() succeeds immediately.
        $this->assertSame(['2026_12_10_010000_FailOnce'], $manager->migrate());
    }

    public function testLockIsReleasedInFinallyWhenMigrationThrowsOnMemorySqlite(): void
    {
        $workDir = $this->makeTempDir('finally_mem');
        $migDir = $workDir . '/migs';
        \mkdir($migDir, 0o777, true);
        $flagFile = $workDir . '/fail_once_mem.flag';
        \file_put_contents($flagFile, '1');

        $flagExport = \var_export($flagFile, true);
        $this->writeMigration(
            $migDir,
            '2026_12_10_010001_FailOnceMem',
            'if (\is_file(' . $flagExport . ')) {' . "\n"
            . '            \unlink(' . $flagExport . ');' . "\n"
            . '            throw new \RuntimeException(\'mem failure\');' . "\n"
            . '        }' . "\n"
            . '        $schema->raw(\'CREATE TABLE lock_mem_ok (id INTEGER PRIMARY KEY)\');',
            '$schema->dropIfExists(\'lock_mem_ok\');',
        );

        $db = $this->memoryDb();
        $manager = new MigrationManager($db, 'vendor/mem', lockTimeout: 0);
        $manager->addPath($migDir);

        try {
            $manager->migrate();
            $this->fail('Expected RuntimeException from failing up()');
        } catch (RuntimeException $e) {
            $this->assertSame('mem failure', $e->getMessage());
        }

        $this->assertSame(['2026_12_10_010001_FailOnceMem'], $manager->migrate());
    }

    #[TestWith(['23000'], 'failing statement')]
    #[TestWith([null], 'uncommitted return')]
    public function testSqliteMigrationRollsBackOpenTransactionBeforeUnlock(?string $sqlState): void
    {
        $dbPath = $this->makeTempDir('sqlite_open_transaction') . '/migration.sqlite';
        $this->assertOpenTransactionMigrationIsRolledBack(
            $this->fileDb($dbPath),
            $this->fileDb($dbPath),
            'vendor/open_transaction',
            'lock_open_transaction',
            $sqlState,
        );
    }

    // ── Distinct scopes vs same scope (in-memory SQLite) ──────────

    public function testDistinctScopesDoNotBlockEachOtherWhileSameScopeFailsFast(): void
    {
        $workDir = $this->makeTempDir('mem_scopes');
        $dirA = $workDir . '/a';
        $dirB = $workDir . '/b';
        \mkdir($dirA, 0o777, true);
        \mkdir($dirB, 0o777, true);

        $db = $this->memoryDb();

        $this->writeMigration(
            $dirB,
            '2026_12_10_020001_ScopeB',
            '$schema->raw(\'CREATE TABLE lock_scope_b (id INTEGER PRIMARY KEY)\');',
            '$schema->dropIfExists(\'lock_scope_b\');',
        );

        // Inside vendor/a's up():
        // 1. Nested call on vendor/b MUST succeed (distinct scope).
        // 2. Nested call on vendor/a MUST fail immediately even with lockTimeout=5.
        $GLOBALS['__razy_lock_test_db'] = $db;
        $GLOBALS['__razy_lock_test_dir_b'] = $dirB;
        $GLOBALS['__razy_lock_test_same_scope_error'] = null;
        $GLOBALS['__razy_lock_test_same_scope_elapsed'] = null;
        $GLOBALS['__razy_lock_test_b_applied'] = null;

        $this->writeMigration(
            $dirA,
            '2026_12_10_020000_ScopeA',
            '$db = $GLOBALS[\'__razy_lock_test_db\'];' . "\n"
            . '        $b = new \Razy\Database\MigrationManager($db, \'vendor/b\', lockTimeout: 0);' . "\n"
            . '        $b->addPath($GLOBALS[\'__razy_lock_test_dir_b\']);' . "\n"
            . '        $GLOBALS[\'__razy_lock_test_b_applied\'] = $b->migrate();' . "\n"
            . '        $reentrant = new \Razy\Database\MigrationManager($db, \'vendor/a\', lockTimeout: 5);' . "\n"
            . '        $t0 = \microtime(true);' . "\n"
            . '        try {' . "\n"
            . '            $reentrant->migrate();' . "\n"
            . '        } catch (\Razy\Exception\DatabaseException $e) {' . "\n"
            . '            $GLOBALS[\'__razy_lock_test_same_scope_error\'] = $e->getMessage();' . "\n"
            . '        }' . "\n"
            . '        $GLOBALS[\'__razy_lock_test_same_scope_elapsed\'] = \microtime(true) - $t0;' . "\n"
            . '        $schema->raw(\'CREATE TABLE lock_scope_a (id INTEGER PRIMARY KEY)\');',
            '$schema->dropIfExists(\'lock_scope_a\');',
        );

        try {
            $a = new MigrationManager($db, 'vendor/a', lockTimeout: 0);
            $a->addPath($dirA);

            $this->assertSame(['2026_12_10_020000_ScopeA'], $a->migrate());
            $this->assertSame(['2026_12_10_020001_ScopeB'], $GLOBALS['__razy_lock_test_b_applied']);
            $this->assertIsString($GLOBALS['__razy_lock_test_same_scope_error']);
            $this->assertStringContainsString('migration lock', \strtolower($GLOBALS['__razy_lock_test_same_scope_error']));
            $this->assertLessThan(0.5, $GLOBALS['__razy_lock_test_same_scope_elapsed'], 'in-memory lock must fail immediately, not sleep');
        } finally {
            unset(
                $GLOBALS['__razy_lock_test_db'],
                $GLOBALS['__razy_lock_test_dir_b'],
                $GLOBALS['__razy_lock_test_same_scope_error'],
                $GLOBALS['__razy_lock_test_same_scope_elapsed'],
                $GLOBALS['__razy_lock_test_b_applied'],
            );
        }
    }

    // ── Deterministic key derivation ──────────────────────────────

    public function testDeterministicLockKeysDifferAcrossScopesAndTablePrefixes(): void
    {
        [$a1, $a2] = MigrationLock::postgresKeyPair('razy_migrations', 'vendor/a');
        [$a1Again, $a2Again] = MigrationLock::postgresKeyPair('razy_migrations', 'vendor/a');
        [$b1, $b2] = MigrationLock::postgresKeyPair('razy_migrations', 'vendor/b');
        [$p1, $p2] = MigrationLock::postgresKeyPair('pref_razy_migrations', 'vendor/a');

        $this->assertSame([$a1, $a2], [$a1Again, $a2Again]);
        $this->assertNotSame([$a1, $a2], [$b1, $b2]);
        $this->assertNotSame([$a1, $a2], [$p1, $p2]);

        foreach ([$a1, $a2, $b1, $b2, $p1, $p2] as $k) {
            $this->assertGreaterThanOrEqual(-2147483648, $k);
            $this->assertLessThanOrEqual(2147483647, $k);
        }

        $mA = MigrationLock::mysqlKey('razy_migrations', 'vendor/a');
        $mB = MigrationLock::mysqlKey('razy_migrations', 'vendor/b');
        $mP = MigrationLock::mysqlKey('pref_razy_migrations', 'vendor/a');

        $this->assertSame('razy_mig_' . \substr(\hash('sha256', 'razy_migrations:vendor/a'), 0, 48), $mA);
        $this->assertLessThanOrEqual(64, \strlen($mA));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+$/', $mA);
        $this->assertNotSame($mA, $mB);
        $this->assertNotSame($mA, $mP);
        $namedDatabase = MigrationLock::mysqlKey('razy_migrations', 'vendor/a', 'inventory');
        $this->assertNotSame($mA, $namedDatabase);
        $this->assertSame($namedDatabase, MigrationLock::mysqlKey('razy_migrations', 'vendor/a', 'Inventory'));
        $this->assertNotSame($namedDatabase, MigrationLock::mysqlKey('razy_migrations', 'vendor/a', 'warehouse'));

        $sA = MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'razy_migrations', 'vendor/a');
        $sB = MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'razy_migrations', 'vendor/b');
        $sP = MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'pref_razy_migrations', 'vendor/a');
        $this->assertStringEndsWith('.lock', $sA);
        $this->assertNotSame($sA, $sB);
        $this->assertNotSame($sA, $sP);
        $this->assertSame($sA, MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'RAZY_MIGRATIONS', 'vendor/a'));
        $this->assertNotSame($sA, MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'razy_migrations', 'vendor/A'));
    }

    public function testCallerTransactionsRefuseLocksBeforeTouchingSqlOrFiles(): void
    {
        $directory = $this->makeTempDir('sqlite_transaction');
        $fileDb = $this->fileDb($directory . '/migration.sqlite');
        $pdo = $fileDb->getDBAdapter();

        $fileDb->beginTransaction();
        try {
            $this->assertLockRefused($fileDb, 'while a database transaction is active');
        } finally {
            $fileDb->rollback();
        }

        $pdo->beginTransaction();
        try {
            $this->assertFalse($fileDb->inTransaction());
            $this->assertLockRefused($fileDb, 'while a database transaction is active');
        } finally {
            $pdo->rollBack();
        }
        $this->assertSame([], \glob($directory . '/.razy-migrate-*.lock'));

        foreach (['pgsql', 'mysql'] as $driverType) {
            $serverPdo = new RecordingLockPdo([1]);
            $serverPdo->transactionActive = true;
            $this->assertLockRefused($this->databaseWithFakeDriver($driverType, $serverPdo), 'while a database transaction is active');
            $this->assertSame([], $serverPdo->queries);
        }
    }

    public function testServerLocksRejectSamePdoReentryAndAllowOtherTargets(): void
    {
        foreach (['pgsql', 'mysql'] as $driverType) {
            $pdo = new RecordingLockPdo([1, 1, 1, 1]);
            $db = $this->databaseWithFakeDriver($driverType, $pdo);
            $samePdo = $this->databaseWithFakeDriver($driverType, $pdo);

            MigrationLock::run($db, 'RAZY_MIGRATIONS', 'vendor/scope', 0, function () use ($pdo, $samePdo): void {
                $beforeReentry = $pdo->queries;
                $this->assertLockRefused($samePdo, 'Cannot reenter migration lock');
                $this->assertSame($beforeReentry, $pdo->queries);

                $this->assertSame('other scope', MigrationLock::run($samePdo, 'RAZY_MIGRATIONS', 'vendor/Scope', 0, static fn () => 'other scope'));
                $this->assertSame('other table', MigrationLock::run($samePdo, 'other_migrations', 'vendor/scope', 0, static fn () => 'other table'));
            });

            $this->assertSame('released', MigrationLock::run($db, 'RAZY_MIGRATIONS', 'vendor/scope', 0, static fn () => 'released'));
        }
    }

    public function testSqliteCustomDriverUsesPragmaAndFailsClosedWithoutIt(): void
    {
        $path = $this->makeTempDir('sqlite_custom') . '/custom.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $db = $this->databaseWithFakeDriver('sqlite', $pdo);

        $this->assertSame(\realpath($path), MigrationLock::resolveSqliteFilePath($db));
        MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, function () use ($path): void {
            $this->assertFileExists(MigrationLock::sqliteLockPath(\realpath($path), 'razy_migrations', 'vendor/scope'));
        });

        $unidentified = $this->databaseWithFakeDriver('sqlite', new RecordingLockPdo([]));
        $this->assertLockRefused($unidentified, 'Cannot determine the SQLite database path');
    }

    public function testSqliteLockFilenameStaysShortWithLongDatabaseBasename(): void
    {
        // The checkout path stays short on Windows, where the temp directory can exceed MAX_PATH.
        $directory = DIRECTORY_SEPARATOR === '\\' ? SYSTEM_ROOT : $this->makeTempDir('sqlite_long_name');
        $suffix = \bin2hex(\random_bytes(6)) . '.sqlite';
        $dbPath = $directory . DIRECTORY_SEPARATOR . \str_repeat('x', 230 - \strlen($suffix)) . $suffix;
        $lockPath = null;
        try {
            $db = $this->fileDb($dbPath);
            $resolved = MigrationLock::resolveSqliteFilePath($db);
            $this->assertSame(230, \strlen(\basename($resolved)));
            $lockPath = MigrationLock::sqliteLockPath($resolved, 'RAZY_MIGRATIONS', 'vendor/scope');

            MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, function () use ($lockPath, $resolved): void {
                $this->assertSame(\dirname($resolved), \dirname($lockPath));
                $this->assertMatchesRegularExpression('/^\.razy-migrate-[a-f0-9]{32}\.lock$/D', \basename($lockPath));
                $this->assertFileExists($lockPath);
            });
        } finally {
            unset($db);
            if ($lockPath !== null) {
                \unlink($lockPath);
            }
            if (\is_file($dbPath)) {
                \unlink($dbPath);
            }
        }
    }

    public function testSqliteLockPreservesExistingGroupPermissions(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX group permissions are unavailable on Windows.');
        }

        $db = $this->fileDb($this->makeTempDir('sqlite_lock_mode') . '/app.sqlite');
        $lockPath = MigrationLock::sqliteLockPath(MigrationLock::resolveSqliteFilePath($db), 'razy_migrations', 'vendor/scope');
        $this->assertTrue(\touch($lockPath));
        $this->assertTrue(\chmod($lockPath, 0o660));

        MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, function () use ($lockPath): void {
            \clearstatcache(true, $lockPath);
            $this->assertSame(0o660, \fileperms($lockPath) & 0o777);
        });
    }

    public function testSqliteConfiguredPathUsesCaseSensitiveUriPrefix(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows filenames cannot contain a literal colon.');
        }

        $cwd = \getcwd();
        $this->assertIsString($cwd);
        $this->assertTrue(\chdir($this->makeTempDir('sqlite_uri_case')));
        try {
            $suffix = 'app.sqlite?mode=memory&cache=shared';
            $memory = $this->fileDb('file:' . $suffix);
            $literal = $this->fileDb('FILE:' . $suffix);
            $literalPath = \realpath('FILE:' . $suffix);
            $this->assertIsString($literalPath);
            $this->assertNull(MigrationLock::resolveSqliteFilePath($memory));
            $this->assertSame($literalPath, MigrationLock::resolveSqliteFilePath($literal));

            // Force the configured path fallback by making PRAGMA database_list unavailable.
            $adapter = new ReflectionProperty(Database::class, 'adapter');
            $adapter->setValue($memory, new RecordingLockPdo([]));
            $adapter->setValue($literal, new RecordingLockPdo([]));
            $this->assertNull(MigrationLock::resolveSqliteFilePath($memory));
            $this->assertSame($literalPath, MigrationLock::resolveSqliteFilePath($literal));
        } finally {
            \chdir($cwd);
        }
    }

    public function testSharedSqliteMemoryUrisContendAcrossConnectionsAndPrivateOnesDoNot(): void
    {
        $identity = 'mem_' . \bin2hex(\random_bytes(6));
        $a = $this->fileDb("file:{$identity}?mode=memory&cache=private&cache=shared");
        $b = $this->fileDb("file:{$identity}?mode=memory&c%61che=shar%65d");
        $private = $this->fileDb("file:{$identity}?mode=memory&cache=shared&cache=private");
        $different = $this->fileDb("file:{$identity}_other?mode=memory&cache=shared");
        $b->getDBAdapter()->exec('CREATE TABLE only_in_shared_memory (id INTEGER)');
        $this->assertSame('only_in_shared_memory', $a->getDBAdapter()->query("SELECT name FROM sqlite_master WHERE name = 'only_in_shared_memory'")->fetchColumn());

        MigrationLock::run($a, 'RAZY_MIGRATIONS', 'vendor/scope', 0, function () use ($b, $private, $different): void {
            $this->assertLockRefused($b, 'within 0s');
            $this->assertSame('private URI', MigrationLock::run($private, 'razy_migrations', 'vendor/scope', 0, static fn () => 'private URI'));
            $this->assertSame('different URI', MigrationLock::run($different, 'razy_migrations', 'vendor/scope', 0, static fn () => 'different URI'));
            $this->assertSame('other scope', MigrationLock::run($b, 'razy_migrations', 'vendor/Scope', 0, static fn () => 'other scope'));
        });

        $this->assertSame('released', MigrationLock::run($b, 'razy_migrations', 'vendor/scope', 0, static fn () => 'released'));
        MigrationLock::run($this->memoryDb(), 'razy_migrations', 'vendor/scope', 0, function (): void {
            $this->assertSame('fresh memory', MigrationLock::run($this->memoryDb(), 'razy_migrations', 'vendor/scope', 0, static fn () => 'fresh memory'));
        });
    }

    public function testPostgresPollingDoesNotRetryAfterADelayedAttemptConsumesDeadline(): void
    {
        $attempts = 0;

        try {
            MigrationLock::poll(static function () use (&$attempts): bool {
                if (++$attempts === 1) {
                    \usleep(1_050_000);

                    return false;
                }

                return true;
            }, 'vendor/scope', 1);
            $this->fail('A late retry acquired the migration lock');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('within 1s', $e->getMessage());
            $this->assertSame(1, $attempts);
        }
    }

    // ── PostgreSQL SQL & timeout behavior (driver double) ─────────

    public function testPostgresAdvisoryLockAcquireRetryUnlockAndNeverMasksException(): void
    {
        [$k1, $k2] = MigrationLock::postgresKeyPair('razy_migrations', 'vendor/pg');

        // 1. Retry once (false -> true), run critical section, unlock in finally.
        $pdo = new RecordingLockPdo([true]);
        $pdo->setTryLockQueue([false, true]);
        $db = $this->databaseWithFakeDriver('pgsql', $pdo);

        $ran = false;
        MigrationLock::run($db, 'razy_migrations', 'vendor/pg', 1, static function () use (&$ran): void {
            $ran = true;
        });

        $this->assertTrue($ran);
        $this->assertSame('SELECT pg_try_advisory_lock(CAST(? AS integer), CAST(? AS integer))', $pdo->queries[0]['sql']);
        $this->assertSame([1 => $k1, 2 => $k2], $pdo->queries[0]['bindings']);
        $this->assertSame('SELECT pg_try_advisory_lock(CAST(? AS integer), CAST(? AS integer))', $pdo->queries[1]['sql']);
        $this->assertSame('SELECT pg_advisory_unlock(CAST(? AS integer), CAST(? AS integer))', $pdo->queries[2]['sql']);
        $this->assertSame([1 => $k1, 2 => $k2], $pdo->queries[2]['bindings']);

        foreach ($pdo->queries as $q) {
            $this->assertStringNotContainsString('lock_timeout', \strtolower($q['sql']), 'must never mutate session lock_timeout GUC');
        }

        // 2. Timeout (lockTimeout = 0, pg_try_advisory_lock returns false) throws DatabaseException and skips unlock.
        $pdoTimeout = new RecordingLockPdo([]);
        $pdoTimeout->setTryLockQueue([false]);
        $dbTimeout = $this->databaseWithFakeDriver('pgsql', $pdoTimeout);

        try {
            MigrationLock::run($dbTimeout, 'razy_migrations', 'vendor/pg', 0, static function (): void {
            });
            $this->fail('Expected DatabaseException on Postgres advisory lock timeout');
        } catch (DatabaseException $e) {
            $this->assertSame("Could not acquire migration lock for scope 'vendor/pg' within 0s", $e->getMessage());
        }
        $this->assertCount(1, $pdoTimeout->queries, 'must not call pg_advisory_unlock when lock was never acquired');

        // 3. Critical section throws AND unlock throws -> original exception is never masked.
        $pdoThrow = new RecordingLockPdo([]);
        $pdoThrow->setTryLockQueue([true]);
        $pdoThrow->throwOnUnlock = true;
        $dbThrow = $this->databaseWithFakeDriver('pgsql', $pdoThrow);

        try {
            MigrationLock::run($dbThrow, 'razy_migrations', 'vendor/pg', 1, static function (): void {
                throw new RuntimeException('primary failure');
            });
            $this->fail('Expected RuntimeException from critical section');
        } catch (RuntimeException $e) {
            $this->assertSame('primary failure', $e->getMessage());
        }
        $this->assertCount(2, $pdoThrow->queries);
        $this->assertSame('SELECT pg_advisory_unlock(CAST(? AS integer), CAST(? AS integer))', $pdoThrow->queries[1]['sql']);
    }

    // ── MySQL / MariaDB SQL & timeout behavior (driver double) ────

    public function testMysqlAndMariadbGetLockAndReleaseLockBehavior(): void
    {
        $expectedKey = MigrationLock::mysqlKey('razy_migrations', 'vendor/my', 'Inventory');

        foreach (['mysql', 'mariadb'] as $driverType) {
            // 1. Acquire returns 1 -> runs -> RELEASE_LOCK called in finally.
            $pdo = new RecordingLockPdo([]);
            $pdo->setTryLockQueue([1]);
            $pdo->databaseName = 'Inventory';
            $db = $this->databaseWithFakeDriver($driverType, $pdo);

            $result = MigrationLock::run($db, 'razy_migrations', 'vendor/my', 12, static fn (): string => 'ok');

            $this->assertSame('ok', $result);
            $this->assertSame([
                ['sql' => 'SELECT DATABASE()', 'bindings' => []],
                ['sql' => 'SELECT GET_LOCK(?, ?)', 'bindings' => [1 => $expectedKey, 2 => 12]],
                ['sql' => 'SELECT RELEASE_LOCK(?)', 'bindings' => [1 => $expectedKey]],
            ], $pdo->queries);

            // 2. GET_LOCK returns 0 (timeout) or null (server error) -> DatabaseException, no RELEASE_LOCK.
            foreach ([
                [0, "Could not acquire migration lock for scope 'vendor/my' within 3s"],
                [null, "MySQL server error while acquiring migration lock for scope 'vendor/my'."],
            ] as [$badReturn, $expectedMsg]) {
                $pdoFail = new RecordingLockPdo([]);
                $pdoFail->setTryLockQueue([$badReturn]);
                $dbFail = $this->databaseWithFakeDriver($driverType, $pdoFail);

                try {
                    MigrationLock::run($dbFail, 'razy_migrations', 'vendor/my', 3, static function (): void {
                    });
                    $this->fail("Expected DatabaseException for {$driverType} GET_LOCK return " . \var_export($badReturn, true));
                } catch (DatabaseException $e) {
                    $this->assertSame($expectedMsg, $e->getMessage());
                }
                $this->assertCount(2, $pdoFail->queries, 'must not call RELEASE_LOCK when GET_LOCK did not return 1');
            }

            // 3. Critical section throws -> RELEASE_LOCK still called, original exception unmasked.
            $pdoErr = new RecordingLockPdo([]);
            $pdoErr->setTryLockQueue(['1']);
            $dbErr = $this->databaseWithFakeDriver($driverType, $pdoErr);

            try {
                MigrationLock::run($dbErr, 'razy_migrations', 'vendor/my', 5, static function (): void {
                    throw new RuntimeException('mysql up boom');
                });
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException $e) {
                $this->assertSame('mysql up boom', $e->getMessage());
            }
            $this->assertCount(3, $pdoErr->queries);
            $this->assertSame(MigrationLock::mysqlKey('razy_migrations', 'vendor/my'), $pdoErr->queries[1]['bindings'][1]);
            $this->assertSame('SELECT RELEASE_LOCK(?)', $pdoErr->queries[2]['sql']);
        }
    }

    public function testServerUnlockFailuresPropagateAfterSuccessAndPreservePrimaryExceptions(): void
    {
        foreach (['pgsql', 'mysql'] as $driverType) {
            foreach ([false, 0, null, 'error'] as $unlockResult) {
                $pdo = new RecordingLockPdo([1, 1, 1]);
                $pdo->unlockResult = $unlockResult;
                $pdo->throwOnUnlock = $unlockResult === 'error';
                $db = $this->databaseWithFakeDriver($driverType, $pdo);

                try {
                    MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, static fn () => 'body succeeded');
                    $this->fail('A failed unlock was reported as success');
                } catch (DatabaseException $e) {
                    $this->assertStringContainsString('Could not release migration lock', $e->getMessage());
                }

                $primary = new RuntimeException('primary migration failure');
                try {
                    MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, static fn () => throw $primary);
                    $this->fail('The migration failure did not propagate');
                } catch (RuntimeException $e) {
                    $this->assertSame($primary, $e);
                }

                $pdo->unlockResult = $driverType === 'pgsql' ? 't' : '1';
                $pdo->throwOnUnlock = false;
                $this->assertSame('released', MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, static fn () => 'released'));
            }
        }
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testServerReportsBothCleanupFailuresWithoutReturningAnAppliedResult(bool $bodyThrows, bool $rollbackThrows): void
    {
        $scope = 'vendor/cleanup';
        $pdo = new RecordingLockPdo([true]);
        $pdo->throwOnUnlock = true;
        if ($rollbackThrows) {
            $pdo->rollbackError = new PDOException('simulated driver details with password=private');
        }
        $db = $this->databaseWithFakeDriver('pgsql', $pdo);
        $bodyError = new RuntimeException('primary migration failure');
        $result = null;
        $failure = null;
        $log = $this->makeTempDir('migration_cleanup') . '/errors.log';
        $previousLog = \ini_set('error_log', $log);

        try {
            $result = MigrationLock::run($db, 'razy_migrations', $scope, 0, static function () use ($pdo, $bodyThrows, $bodyError): array {
                $pdo->transactionActive = true;
                if ($bodyThrows) {
                    throw $bodyError;
                }

                return ['2026_12_10_030004_Applied'];
            });
        } catch (Throwable $e) {
            $failure = $e;
        } finally {
            \ini_set('error_log', (string) $previousLog);
        }

        $this->assertNull($result);
        $this->assertSame(1, $pdo->rollbackAttempts);
        $this->assertSame(
            'SELECT pg_advisory_unlock(CAST(? AS integer), CAST(? AS integer))',
            $pdo->queries[1]['sql'] ?? null,
        );
        if ($bodyThrows) {
            $this->assertSame($bodyError, $failure);
        } else {
            $this->assertInstanceOf(DatabaseException::class, $failure);
            $this->assertStringContainsString("Rollback and unlock both failed for scope '{$scope}'.", $failure->getMessage());
        }

        $logged = \is_file($log) ? (string) \file_get_contents($log) : '';
        $this->assertStringContainsString("Could not roll back the open migration transaction for scope '{$scope}'.", $logged);
        $this->assertStringContainsString("Could not release migration lock for scope '{$scope}'.", $logged);
        $this->assertStringNotContainsString('password=private', $logged);
    }

    public function testLostServerConnectionBeforeAcquisitionRecoversAndBindsLockToNewPdo(): void
    {
        foreach (['pgsql' => ['08006', 7, 'connection failure'], 'mysql' => ['HY000', 2006, 'server has gone away']] as $driverType => $errorInfo) {
            $lost = new PDOException('simulated lost connection');
            $lost->errorInfo = $errorInfo;
            $oldPdo = new RecordingLockPdo([$lost]);
            $newPdo = new RecordingLockPdo([1]);
            $oldPdo->databaseName = 'old_inventory';
            $newPdo->databaseName = 'new_inventory';
            $db = $this->databaseWithFakeDriver($driverType, $oldPdo);
            $driver = $db->getDriver();
            $driver->reconnectAdapter = $newPdo;
            FakeLockDriver::$reconnectCalls = 0;
            $oldPool = $db->getStatementPool();
            $oldTransaction = $db->getTransaction();

            MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, function () use ($db, $driver, $newPdo, $oldPool, $oldTransaction): void {
                $this->assertSame($newPdo, $db->getDBAdapter());
                $this->assertSame($newPdo, $driver->getAdapter());
                $this->assertTrue($driver->isReconnectSuppressed());
                $this->assertNotSame($oldPool, $db->getStatementPool());
                $this->assertNotSame($oldTransaction, $db->getTransaction());
                $beforeReentry = $newPdo->queries;
                $this->assertLockRefused($db, 'Cannot reenter migration lock');
                $this->assertSame($beforeReentry, $newPdo->queries);
            });

            $this->assertSame(1, FakeLockDriver::$reconnectCalls);
            if ($driverType === 'mysql') {
                $this->assertCount(2, $oldPdo->queries);
                $this->assertSame('SELECT RELEASE_LOCK(?)', $newPdo->queries[2]['sql']);
                $newKey = MigrationLock::mysqlKey('razy_migrations', 'vendor/scope', 'new_inventory');
                $this->assertSame([$newKey, 0], \array_values($newPdo->queries[1]['bindings']));
                $this->assertSame([$newKey], \array_values($newPdo->queries[2]['bindings']));
            } else {
                $this->assertCount(1, $oldPdo->queries);
                $this->assertSame('SELECT pg_advisory_unlock(CAST(? AS integer), CAST(? AS integer))', $newPdo->queries[1]['sql']);
            }
        }
    }

    public function testFailedAcquisitionDoesNotReconnectTwice(): void
    {
        $lost = new PDOException('simulated lost connection');
        $lost->errorInfo = ['HY000', 2006, 'server has gone away'];
        $oldPdo = new RecordingLockPdo([$lost]);
        $newPdo = new RecordingLockPdo([$lost, 1]);
        $db = $this->databaseWithFakeDriver('mysql', $oldPdo);
        $db->getDriver()->reconnectAdapter = $newPdo;
        FakeLockDriver::$reconnectCalls = 0;

        $this->assertLockRefused($db, 'Failed to acquire mysql migration lock');
        $this->assertSame(1, FakeLockDriver::$reconnectCalls);
        $this->assertCount(2, $oldPdo->queries);
        $this->assertCount(2, $newPdo->queries);
        $this->assertSame('can retry', MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, static fn () => 'can retry'));
    }

    public function testMysqlReconnectIsSuppressedWhileRunnerLockIsHeldAndSessionSwapThrows(): void
    {
        $pdo = new RecordingLockPdo([]);
        $pdo->setTryLockQueue([1]);
        $pdo->throwConnectionLossOnNextNonLock = true;

        FakeLockDriver::$reconnectCalls = 0;
        $db = $this->databaseWithFakeDriver('mysql', $pdo);

        // 1. Inside MigrationLock::run(), a MySQL 2006 link loss MUST fail instead of reconnecting on an unlocked session.
        try {
            MigrationLock::run($db, 'razy_migrations', 'vendor/my', 5, static function () use ($db): void {
                $db->execute($db->prepare('SELECT 1'));
            });
            $this->fail('Expected QueryException when MySQL link drops under runner lock');
        } catch (QueryException) {
            $this->assertSame(0, FakeLockDriver::$reconnectCalls, 'Database::execute() must not reconnect while holding a session lock');
            $this->assertSame($pdo, $db->getDBAdapter(), 'adapter must remain the original locked PDO');
        }

        // 2. Even if an adapter is swapped manually during $fn(), MigrationLock::run() detects session loss and fails closed.
        $pdo2 = new RecordingLockPdo([]);
        $pdo2->setTryLockQueue([1]);
        $replacementPdo = new RecordingLockPdo([]);
        $db2 = $this->databaseWithFakeDriver('mysql', $pdo2);

        try {
            MigrationLock::run($db2, 'razy_migrations', 'vendor/my', 5, static function () use ($db2, $replacementPdo): void {
                $prop = new ReflectionProperty(Database::class, 'adapter');
                $prop->setValue($db2, $replacementPdo);
            });
            $this->fail('Expected DatabaseException when locked DB adapter is replaced mid-run');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('session was lost', \strtolower($e->getMessage()));
        }
    }

    public function testSqliteFilenameContainingModeMemoryStillUsesFileFlockAndUriAuthoritiesCanonicalize(): void
    {
        $workDir = $this->makeTempDir('sqlite_uri_edge');
        $trickyPath = $workDir . '/mode=memory.sqlite';
        $db = $this->fileDb($trickyPath);
        $plainReal = \realpath($trickyPath);
        $this->assertSame($plainReal, MigrationLock::resolveSqliteFilePath($db));

        $uriPath = \str_replace('\\', '/', $trickyPath);
        if (\preg_match('~^[A-Za-z]:/~', $uriPath)) {
            $uriPath = '/' . $uriPath;
        }
        $fileUris = [
            'file:' . $uriPath,
            'file://' . $uriPath,
            'file://localhost' . $uriPath,
            'file:' . $uriPath . '?mode=memory&mode=rw',
            'file:' . $uriPath . '?mode=memory&mode=rwc',
            'file:' . $uriPath . '?mode=memory&mode=ro',
            'file:' . $uriPath . '?mode =memory',
            'file:' . $uriPath . '?mode = memory',
            'file:' . $uriPath . "?mode\t=memory",
        ];

        $adapter = new ReflectionProperty(Database::class, 'adapter');
        foreach ($fileUris as $uri) {
            $uriDb = $this->fileDb($uri);
            $this->assertSame($plainReal, MigrationLock::resolveSqliteFilePath($uriDb), "URI variant failed: {$uri}");
            $adapter->setValue($uriDb, new RecordingLockPdo([]));
            $this->assertSame($plainReal, MigrationLock::resolveSqliteFilePath($uriDb), "URI fallback failed: {$uri}");
        }

        $this->assertSqliteUriFlockContention($workDir, $trickyPath, [$trickyPath, ...$fileUris]);

        foreach ([
            ':memory:',
            'file::memory:',
            'file:memdb1?mode=memory&cache=shared',
            'file:' . $uriPath . '?mode=rw&mode=memory',
        ] as $uri) {
            $this->assertNull(MigrationLock::resolveSqliteFilePath($this->fileDb($uri)), "Memory URI misclassified: {$uri}");
        }
    }

    // ── Real PostgreSQL dual-connection test (when PG is configured) ─

    public function testPostgresRealDualConnectionAdvisoryLockContentionAndRelease(): void
    {
        [$db1, $db2] = $this->nativePostgresConnections();
        $pdo = $db1->getDBAdapter();
        $suffix = \bin2hex(\random_bytes(4));
        $scopeA = 'lock/pg_a_' . $suffix;
        $scopeB = 'lock/pg_b_' . $suffix;
        $tableA = 'razy_lock_pga_' . $suffix;
        $tableB = 'razy_lock_pgb_' . $suffix;

        [$dirA1, $dirA2, $dirB] = $this->preparePostgresFixtures($db2, $scopeA, $scopeB, $tableA, $tableB);

        $primaryFailure = null;
        try {
            $mgr1 = new MigrationManager($db1, $scopeA, lockTimeout: 0);
            $mgr1->addPath($dirA1);
            $this->assertSame(['2026_12_10_030000_PgFirst'], $mgr1->migrate());

            // While session 1 held the advisory lock, session 2 on the SAME scope was blocked...
            $this->assertIsString($GLOBALS['__razy_pg_contend_err']);
            $this->assertStringContainsString('migration lock', \strtolower($GLOBALS['__razy_pg_contend_err']));
            // ...while session 2 on a DIFFERENT scope succeeded immediately.
            $this->assertSame(['2026_12_10_030002_PgOther'], $GLOBALS['__razy_pg_other_applied']);

            // Now that session 1 released the advisory lock in finally, session 2 succeeds cleanly.
            $mgr2After = new MigrationManager($db2, $scopeA, lockTimeout: 0);
            $mgr2After->addPath($dirA1);
            $mgr2After->addPath($dirA2);
            $this->assertSame(['2026_12_10_030001_PgSecond'], $mgr2After->migrate());
        } catch (Throwable $e) {
            $primaryFailure = $e;

            throw $e;
        } finally {
            $this->clearPostgresFixtureGlobals();
            try {
                $this->cleanPostgresFixtures($pdo, [$tableA, "{$tableA}_2", $tableB], $scopeA, $scopeB);
            } catch (PDOException $e) {
                if ($primaryFailure === null) {
                    throw $e;
                }
            }
        }
    }

    #[TestWith(['23505'], 'aborted transaction')]
    #[TestWith([null], 'uncommitted return')]
    public function testPostgresMigrationRollsBackOpenTransactionBeforeUnlock(?string $sqlState): void
    {
        [$db1, $db2] = $this->nativePostgresConnections();
        $pdo = $db1->getDBAdapter();
        $suffix = \bin2hex(\random_bytes(4));
        $scope = 'lock/pg_transaction_' . $suffix;
        $table = 'razy_lock_pg_transaction_' . $suffix;

        try {
            $this->assertOpenTransactionMigrationIsRolledBack($db1, $db2, $scope, $table, $sqlState);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->cleanPostgresFixtures($pdo, [$table], $scope);
        }
    }

    // ── CLI --lock-timeout validation & wiring ────────────────────

    public function testCliRejectsInvalidLockTimeoutValues(): void
    {
        $invalidArgs = [
            '--lock-timeout=-1',
            '--lock-timeout=abc',
            '--lock-timeout=1.5',
            '--lock-timeout=',
            '--lock-timeout',
            '--lock-timeout=00099999999999999999999',
        ];

        foreach ($invalidArgs as $flag) {
            [$exitCode, $output] = $this->runMigrateCli(['nonexistent_dist', $flag]);
            $this->assertNotSame(0, $exitCode, "Expected non-zero exit for {$flag}");
            $this->assertStringContainsString('[ERROR]', $output, "Expected [ERROR] output for {$flag}");
            $this->assertStringContainsString('--lock-timeout', $output, "Expected --lock-timeout mention for {$flag}");
        }
    }

    public function testCliAcceptsZeroPaddedTimeoutAsZero(): void
    {
        $zero = $this->runMigrateCli(['nonexistent_dist', '--lock-timeout=0']);
        $padded = $this->runMigrateCli(['nonexistent_dist', '--lock-timeout=00']);

        $this->assertSame($zero, $padded);
        $this->assertStringContainsString('Distributor folder not found', $padded[1]);
    }

    public function testReadLineTimeoutDoesNotBlockOnAPartialFlush(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP stream_select() on Windows proc_open() pipes can report ready without data (GH-16889).');
        }

        $script = 'echo "READY\npartial"; flush(); usleep(1500000);';
        $proc = \proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        try {
            $this->assertSame('READY', \trim((string) $this->readLineWithTimeout($pipes[1], 5)));
            $start = \hrtime(true);
            $this->assertNull($this->readLineWithTimeout($pipes[1], 0.05));
            $this->assertLessThan(500_000_000, \hrtime(true) - $start);
        } finally {
            \proc_terminate($proc);
            \fclose($pipes[1]);
            \proc_close($proc);
        }
    }

    public function testCliDocumentsAndWiresLockTimeoutOnlyOnWritePaths(): void
    {
        $src = (string) \file_get_contents(SYSTEM_ROOT . '/src/system/terminal/migrate.inc.php');

        $this->assertStringContainsString('--lock-timeout=<seconds>', $src);
        $this->assertStringContainsString('$manager->setLockTimeout($lockTimeout);', $src);

        $statusPos = \strpos($src, 'if ($statusOnly)');
        $setTimeoutPos = \strpos($src, '$manager->setLockTimeout($lockTimeout);');
        $this->assertIsInt($statusPos);
        $this->assertIsInt($setTimeoutPos);
        $this->assertGreaterThan($statusPos, $setTimeoutPos, '--status must return before write-path lock configuration');
    }

    private function assertOpenTransactionMigrationIsRolledBack(
        Database $db1,
        Database $db2,
        string $scope,
        string $table,
        ?string $sqlState,
    ): void {
        $directory = $this->makeTempDir('open_transaction_migration');
        $name = '2026_12_10_030003_OpenTransaction';
        $create = '$schema->raw(' . \var_export("CREATE TABLE {$table} (id INTEGER PRIMARY KEY)", true) . ');';
        $drop = '$schema->dropIfExists(' . \var_export($table, true) . ');';
        $up = '$db = $schema->getDatabase();' . "\n";
        if ($sqlState === null) {
            $up .= '$db->getDBAdapter()->beginTransaction();' . "\n" . $create;
        } else {
            $insert = '$schema->raw(' . \var_export("INSERT INTO {$table} (id) VALUES (1)", true) . ');';
            $up .= '$db->beginTransaction();' . "\n" . $create . "\n"
                . '$db->beginTransaction();' . "\n" . $insert . "\n" . $insert;
        }
        $this->writeMigration($directory, $name, $up, $drop);

        $manager = new MigrationManager($db1, $scope, lockTimeout: 0);
        $manager->addPath($directory);

        try {
            $manager->migrate();
            $this->fail('Expected migrate() to throw after up() left an open transaction');
        } catch (DatabaseException $e) {
            if ($sqlState === null) {
                $this->assertStringContainsString('left a database transaction open', $e->getMessage());
            } else {
                $this->assertInstanceOf(QueryException::class, $e);
                $cause = $e->getPrevious();
                $this->assertInstanceOf(PDOException::class, $cause);
                $this->assertSame($sqlState, $cause->errorInfo[0]);
            }
        }

        $this->assertFalse($db1->getDBAdapter()->inTransaction());
        $this->assertSame(0, $db1->getTransactionLevel());
        $this->assertFalse($db1->isTableExists($table));
        $this->assertSame([], $manager->getApplied());

        // The same migration can be retried through a second connection immediately.
        $this->writeMigration($directory, $name, $create, $drop);
        $retry = new MigrationManager($db2, $scope, lockTimeout: 0);
        $retry->addPath($directory);
        $this->assertSame([$name], $retry->migrate());
        $this->assertTrue($db1->isTableExists($table));
    }

    /** @param list<string> $paths */
    private function assertSqliteUriFlockContention(string $workDir, string $lockTarget, array $paths): void
    {
        $worker = $workDir . '/hold_tricky.php';
        $autoload = \var_export(SYSTEM_ROOT . '/vendor/autoload.php', true);
        $workerCode = <<<PHP
            <?php
            declare(strict_types=1);
            require {$autoload};
            \$db = new \\Razy\\Database('child_tricky');
            \$db->connectWithDriver('sqlite', ['database' => \$argv[1]]);
            \\Razy\\Database\\MigrationLock::run(\$db, 'razy_migrations', 'vendor/scope', 5, static function (): void {
                echo "LOCKED\\n";
                \\flush();
                \\fgets(STDIN);
            });
            echo "DONE\\n";
            PHP;
        \file_put_contents($worker, $workerCode);

        $proc = \proc_open([PHP_BINARY, $worker, $lockTarget], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        try {
            $this->assertSame('LOCKED', \trim((string) $this->readLineWithTimeout($pipes[1], 10)));
            foreach ($paths as $path) {
                $this->assertLockRefused($this->fileDb($path), 'within 0s');
            }

            \fwrite($pipes[0], "GO\n");
            $this->assertSame('DONE', \trim((string) $this->readLineWithTimeout($pipes[1], 10)));
        } finally {
            foreach ($pipes as $pipe) {
                \fclose($pipe);
            }
            \proc_close($proc);
        }
    }

    /** @return array{Database, Database} */
    private function nativePostgresConnections(): array
    {
        $host = \getenv('RAZY_TEST_PGSQL_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('RAZY_TEST_PGSQL_HOST not set');
        }

        $config = [
            'host' => $host,
            'port' => (int) (\getenv('RAZY_TEST_PGSQL_PORT') ?: 5432),
            'database' => \getenv('RAZY_TEST_PGSQL_DB') ?: 'razy_test',
            'username' => \getenv('RAZY_TEST_PGSQL_USER') ?: 'razy',
            'password' => \getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy',
        ];

        $db1 = new Database('pg_lock_1_' . \bin2hex(\random_bytes(4)));
        $db2 = new Database('pg_lock_2_' . \bin2hex(\random_bytes(4)));
        $this->assertTrue($db1->connectWithDriver('pgsql', $config), 'failed to connect first PostgreSQL session');
        $this->assertTrue($db2->connectWithDriver('pgsql', $config), 'failed to connect second PostgreSQL session');

        $db1->getDBAdapter()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $db2->getDBAdapter()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        return [$db1, $db2];
    }

    /** @return array{string, string, string} */
    private function preparePostgresFixtures(Database $db2, string $scopeA, string $scopeB, string $tableA, string $tableB): array
    {
        $workDir = $this->makeTempDir('pg_live');
        $dirA1 = $workDir . '/a1';
        $dirA2 = $workDir . '/a2';
        $dirB = $workDir . '/b';
        \mkdir($dirA1, 0o777, true);
        \mkdir($dirA2, 0o777, true);
        \mkdir($dirB, 0o777, true);

        $this->writeMigration(
            $dirA2,
            '2026_12_10_030001_PgSecond',
            '$schema->raw(\'CREATE TABLE IF NOT EXISTS ' . $tableA . '_2 (id SERIAL PRIMARY KEY)\');',
            '$schema->dropIfExists(\'' . $tableA . '_2\');',
        );
        $this->writeMigration(
            $dirB,
            '2026_12_10_030002_PgOther',
            '$schema->raw(\'CREATE TABLE IF NOT EXISTS ' . $tableB . ' (id SERIAL PRIMARY KEY)\');',
            '$schema->dropIfExists(\'' . $tableB . '\');',
        );

        $GLOBALS['__razy_pg_db2'] = $db2;
        $GLOBALS['__razy_pg_scope_a'] = $scopeA;
        $GLOBALS['__razy_pg_scope_b'] = $scopeB;
        $GLOBALS['__razy_pg_dir_a2'] = $dirA2;
        $GLOBALS['__razy_pg_dir_b'] = $dirB;
        $GLOBALS['__razy_pg_contend_err'] = null;
        $GLOBALS['__razy_pg_other_applied'] = null;

        $this->writeMigration(
            $dirA1,
            '2026_12_10_030000_PgFirst',
            '$schema->raw(\'CREATE TABLE IF NOT EXISTS ' . $tableA . ' (id SERIAL PRIMARY KEY)\');' . "\n"
            . '        $mgr2 = new \Razy\Database\MigrationManager($GLOBALS[\'__razy_pg_db2\'], $GLOBALS[\'__razy_pg_scope_a\'], lockTimeout: 0);' . "\n"
            . '        $mgr2->addPath($GLOBALS[\'__razy_pg_dir_a2\']);' . "\n"
            . '        try {' . "\n"
            . '            $mgr2->migrate();' . "\n"
            . '        } catch (\Razy\Exception\DatabaseException $e) {' . "\n"
            . '            $GLOBALS[\'__razy_pg_contend_err\'] = $e->getMessage();' . "\n"
            . '        }' . "\n"
            . '        $mgrB = new \Razy\Database\MigrationManager($GLOBALS[\'__razy_pg_db2\'], $GLOBALS[\'__razy_pg_scope_b\'], lockTimeout: 0);' . "\n"
            . '        $mgrB->addPath($GLOBALS[\'__razy_pg_dir_b\']);' . "\n"
            . '        $GLOBALS[\'__razy_pg_other_applied\'] = $mgrB->migrate();',
            '$schema->dropIfExists(\'' . $tableA . '\');',
        );

        return [$dirA1, $dirA2, $dirB];
    }

    private function clearPostgresFixtureGlobals(): void
    {
        unset(
            $GLOBALS['__razy_pg_db2'],
            $GLOBALS['__razy_pg_scope_a'],
            $GLOBALS['__razy_pg_scope_b'],
            $GLOBALS['__razy_pg_dir_a2'],
            $GLOBALS['__razy_pg_dir_b'],
            $GLOBALS['__razy_pg_contend_err'],
            $GLOBALS['__razy_pg_other_applied'],
        );
    }

    /** @param list<string> $tables */
    private function cleanPostgresFixtures(PDO $pdo, array $tables, string $scopeA, ?string $scopeB = null): void
    {
        foreach ($tables as $table) {
            $pdo->exec("DROP TABLE IF EXISTS \"{$table}\"");
        }
        $exists = $pdo->prepare('SELECT to_regclass(CAST(? AS text))');
        foreach ([MigrationManager::TRACKING_TABLE, MigrationManager::MANIFEST_TABLE] as $table) {
            $exists->execute([$table]);
            $registeredTable = $exists->fetchColumn();
            $exists->closeCursor();
            if (\is_string($registeredTable)) {
                $pdo->prepare("DELETE FROM \"{$table}\" WHERE scope IN (?, ?)")->execute([$scopeA, $scopeB]);
            }
        }
    }

    // ── Helpers ───────────────────────────────────────────────────

    private function assertLockRefused(Database $db, string $message): void
    {
        try {
            MigrationLock::run($db, 'razy_migrations', 'vendor/scope', 0, function (): void {
                $this->fail('The critical section ran after lock refusal');
            });
            $this->fail('Expected the migration lock to be refused');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function memoryDb(): Database
    {
        static $counter = 0;
        $db = new Database('lock_mem_' . (++$counter));
        $this->assertTrue($db->connectWithDriver('sqlite', ['database' => ':memory:']));

        return $db;
    }

    private function fileDb(string $path): Database
    {
        static $counter = 0;
        $db = new Database('lock_file_' . (++$counter));
        $this->assertTrue($db->connectWithDriver('sqlite', ['database' => $path]));

        return $db;
    }

    private function makeTempDir(string $prefix): string
    {
        $dir = \sys_get_temp_dir() . '/razy_' . $prefix . '_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function writeMigration(string $dir, string $name, string $upBody, string $downBody): void
    {
        $code = "<?php\n"
            . "return new class extends \\Razy\\Database\\Migration {\n"
            . "    public function up(\\Razy\\Database\\SchemaBuilder \$schema): void\n"
            . "    {\n"
            . "        {$upBody}\n"
            . "    }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void\n"
            . "    {\n"
            . "        {$downBody}\n"
            . "    }\n"
            . "};\n";
        \file_put_contents("{$dir}/{$name}.php", $code);
    }

    /**
     * @param resource $stream
     */
    private function readLineWithTimeout($stream, float $timeoutSeconds): ?string
    {
        \stream_set_blocking($stream, false);
        $deadline = \hrtime(true) + $timeoutSeconds * 1_000_000_000;
        $buffer = '';

        while (($remaining = $deadline - \hrtime(true)) > 0) {
            $micros = (int) \ceil($remaining / 1_000);
            $read = [$stream];
            $write = null;
            $except = null;
            if (!@\stream_select($read, $write, $except, \intdiv($micros, 1_000_000), $micros % 1_000_000)) {
                continue;
            }

            // Read only through this line so a later read can consume the next one.
            $chunk = \fread($stream, 1);
            if ($chunk === false || ($chunk === '' && \feof($stream))) {
                return $buffer !== '' ? $buffer : null;
            }
            $buffer .= $chunk;
            if ($chunk === "\n") {
                return $buffer;
            }
        }

        return null;
    }

    /**
     * Execute src/system/terminal/migrate.inc.php in a clean PHP subprocess.
     *
     * @param list<string> $args
     *
     * @return array{0: int, 1: string}
     */
    private function runMigrateCli(array $args): array
    {
        $autoload = \var_export(SYSTEM_ROOT . '/vendor/autoload.php', true);
        $root = \var_export(SYSTEM_ROOT, true);
        $script = \var_export(SYSTEM_ROOT . '/src/system/terminal/migrate.inc.php', true);
        $argsExport = \var_export($args, true);

        $code = <<<PHP
            define('SYSTEM_ROOT', {$root});
            require {$autoload};
            \$fn = require {$script};
            \$term = new class {
                public function writeLineLogging(string \$line, bool \$nl = false): void {
                    echo \$line . (\$nl ? "\\n" : '');
                }
            };
            \$bound = \$fn->bindTo(\$term, \$term);
            \$bound(...{$argsExport});
            PHP;

        $proc = \proc_open(
            [PHP_BINARY, '-r', $code],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );
        $this->assertIsResource($proc);
        \fclose($pipes[0]);
        $stdout = (string) \stream_get_contents($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $exitCode = \proc_close($proc);

        return [$exitCode, $stdout . $stderr];
    }

    private function databaseWithFakeDriver(string $driverType, PDO $pdo): Database
    {
        static $idx = 0;
        $alias = 'fake_lock_' . $driverType . '_' . (++$idx);
        FakeLockDriver::$nextType = $driverType;
        FakeLockDriver::$nextPdo = $pdo;
        Database::registerDriver($alias, FakeLockDriver::class);

        $db = new Database('fake_lock_db_' . $idx);
        $this->assertTrue($db->connectWithDriver($alias, []));

        return $db;
    }

    private function removeDirectory(string $dir): void
    {
        $entries = \scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (\is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @\unlink($path);
            }
        }

        @\rmdir($dir);
    }
}

/**
 * Minimal in-memory PDO double that records advisory-lock SQL and bindings
 * without requiring a live PostgreSQL or MySQL server.
 */
final class RecordingLockPdo extends PDO
{
    /** @var list<array{sql: string, bindings: array<int|string, mixed>}> */
    public array $queries = [];

    public bool $throwOnUnlock = false;

    public mixed $unlockResult = 1;

    public bool $transactionActive = false;

    public ?PDOException $rollbackError = null;

    public int $rollbackAttempts = 0;

    public ?string $databaseName = null;

    public bool $throwConnectionLossOnNextNonLock = false;

    /** @var list<mixed> */
    private array $tryLockQueue = [];

    /**
     * @param list<mixed> $tryLockQueue
     */
    public function __construct(array $tryLockQueue)
    {
        $this->tryLockQueue = $tryLockQueue;
    }

    /**
     * @param list<mixed> $queue
     */
    public function setTryLockQueue(array $queue): void
    {
        $this->tryLockQueue = $queue;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new RecordingLockStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query === 'PRAGMA database_list') {
            return false;
        }
        $stmt = $this->prepare($query);
        $stmt->execute();

        return $stmt;
    }

    public function inTransaction(): bool
    {
        return $this->transactionActive;
    }

    public function rollBack(): bool
    {
        ++$this->rollbackAttempts;
        if ($this->rollbackError !== null) {
            throw $this->rollbackError;
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    public function recordExecution(string $sql, array $bindings): mixed
    {
        $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

        $upper = \strtoupper($sql);
        if ($upper === 'SELECT DATABASE()') {
            return $this->databaseName;
        }
        if (\str_contains($upper, 'UNLOCK') || \str_contains($upper, 'RELEASE_LOCK')) {
            if ($this->throwOnUnlock) {
                throw new RuntimeException('simulated unlock error');
            }

            return $this->unlockResult;
        }

        if ($this->throwConnectionLossOnNextNonLock && !\str_contains($upper, 'LOCK')) {
            $this->throwConnectionLossOnNextNonLock = false;
            $e = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            $e->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

            throw $e;
        }

        if ($this->tryLockQueue !== []) {
            $result = \array_shift($this->tryLockQueue);
            if ($result instanceof PDOException) {
                throw $result;
            }

            return $result;
        }

        return false;
    }
}

/**
 * PDOStatement double paired with RecordingLockPdo.
 */
final class RecordingLockStatement extends PDOStatement
{
    /** @var array<int|string, mixed> */
    private array $bindings = [];

    private mixed $lastResult = false;

    public function __construct(
        private readonly RecordingLockPdo $pdo,
        private readonly string $sql,
    ) {
    }

    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = $value;

        return true;
    }

    public function execute(?array $params = null): bool
    {
        if ($params !== null) {
            $this->bindings = $params;
        }
        $this->lastResult = $this->pdo->recordExecution($this->sql, $this->bindings);

        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->lastResult;
    }

    public function closeCursor(): bool
    {
        return true;
    }
}

/**
 * Custom Driver stub injecting a RecordingLockPdo with an arbitrary driver type.
 */
final class FakeLockDriver extends Driver
{
    public static string $nextType = 'pgsql';

    public static ?PDO $nextPdo = null;

    public static int $reconnectCalls = 0;

    public ?PDO $reconnectAdapter = null;

    private string $type = 'pgsql';

    public function getType(): string
    {
        return $this->type;
    }

    public function isConnectionLoss(PDOException $e): bool
    {
        return match ($this->type) {
            'mysql' => ($e->errorInfo[1] ?? null) === 2006,
            'pgsql' => ($e->errorInfo[0] ?? null) === '08006',
            default => false,
        };
    }

    public function reconnect(): bool
    {
        ++self::$reconnectCalls;
        $this->adapter = $this->reconnectAdapter ?? new RecordingLockPdo([]);
        $this->connected = true;

        return true;
    }

    public function connect(array $config): bool
    {
        $this->type = self::$nextType;
        $this->adapter = self::$nextPdo;
        $this->connected = $this->adapter !== null;

        return $this->connected;
    }

    public function getConnectionOptions(): array
    {
        return [];
    }

    public function tableExists(string $tableName): bool
    {
        return false;
    }

    public function getCharset(): array
    {
        return [];
    }

    public function getCollation(string $charset): array
    {
        return [];
    }

    public function setTimezone(string $timezone): void
    {
    }

    public function getLimitSyntax(int $position, int $length): string
    {
        return '';
    }

    public function getAutoIncrementSyntax(int $length): string
    {
        return '';
    }

    public function getUpsertSyntax(string $tableName, array $columns, array $duplicateKeys, callable $valueGetter): string
    {
        return '';
    }

    public function getConcatSyntax(array $parts): string
    {
        return '';
    }
}
