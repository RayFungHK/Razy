<?php

declare(strict_types=1);

namespace Razy\Tests;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\Driver;
use Razy\Database\MigrationLock;
use Razy\Database\MigrationManager;
use Razy\Exception\DatabaseException;
use Razy\Exception\QueryException;
use ReflectionProperty;
use RuntimeException;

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

        $sA = MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'razy_migrations', 'vendor/a');
        $sB = MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'razy_migrations', 'vendor/b');
        $sP = MigrationLock::sqliteLockPath('/tmp/app.sqlite', 'pref_razy_migrations', 'vendor/a');
        $this->assertStringEndsWith('.razy-migrate.lock', $sA);
        $this->assertNotSame($sA, $sB);
        $this->assertNotSame($sA, $sP);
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
        $this->assertSame('SELECT pg_try_advisory_lock(?, ?)', $pdo->queries[0]['sql']);
        $this->assertSame([1 => $k1, 2 => $k2], $pdo->queries[0]['bindings']);
        $this->assertSame('SELECT pg_try_advisory_lock(?, ?)', $pdo->queries[1]['sql']);
        $this->assertSame('SELECT pg_advisory_unlock(?, ?)', $pdo->queries[2]['sql']);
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
        $this->assertSame('SELECT pg_advisory_unlock(?, ?)', $pdoThrow->queries[1]['sql']);
    }

    // ── MySQL / MariaDB SQL & timeout behavior (driver double) ────

    public function testMysqlAndMariadbGetLockAndReleaseLockBehavior(): void
    {
        $expectedKey = MigrationLock::mysqlKey('razy_migrations', 'vendor/my');

        foreach (['mysql', 'mariadb'] as $driverType) {
            // 1. Acquire returns 1 -> runs -> RELEASE_LOCK called in finally.
            $pdo = new RecordingLockPdo([]);
            $pdo->setTryLockQueue([1]);
            $db = $this->databaseWithFakeDriver($driverType, $pdo);

            $result = MigrationLock::run($db, 'razy_migrations', 'vendor/my', 12, static fn (): string => 'ok');

            $this->assertSame('ok', $result);
            $this->assertCount(2, $pdo->queries);
            $this->assertSame('SELECT GET_LOCK(?, ?)', $pdo->queries[0]['sql']);
            $this->assertSame([1 => $expectedKey, 2 => 12], $pdo->queries[0]['bindings']);
            $this->assertSame('SELECT RELEASE_LOCK(?)', $pdo->queries[1]['sql']);
            $this->assertSame([1 => $expectedKey], $pdo->queries[1]['bindings']);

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
                $this->assertCount(1, $pdoFail->queries, 'must not call RELEASE_LOCK when GET_LOCK did not return 1');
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
            $this->assertCount(2, $pdoErr->queries);
            $this->assertSame('SELECT RELEASE_LOCK(?)', $pdoErr->queries[1]['sql']);
        }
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

        // 1. Real file whose name contains `mode=memory` MUST resolve to its file path and use cross-process flock().
        $resolved = MigrationLock::resolveSqliteFilePath($db);
        $this->assertSame(\realpath($trickyPath), $resolved);

        $workerScript = $workDir . '/hold_tricky.php';
        $autoload = \var_export(SYSTEM_ROOT . '/vendor/autoload.php', true);
        $workerCode = <<<PHP
            <?php
            declare(strict_types=1);
            require {$autoload};
            \$db = new \\Razy\\Database('child_tricky');
            \$db->connectWithDriver('sqlite', ['database' => \$argv[1]]);
            \\Razy\\Database\\MigrationLock::run(\$db, 'razy_migrations', 'vendor/tricky', 5, static function (): void {
                echo "LOCKED\\n";
                if (\\function_exists('flush')) { \\flush(); }
                \\fgets(STDIN);
            });
            echo "DONE\\n";
            PHP;
        \file_put_contents($workerScript, $workerCode);

        $proc = \proc_open([PHP_BINARY, $workerScript, $trickyPath], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        try {
            $ready = $this->readLineWithTimeout($pipes[1], 10.0);
            $this->assertSame('LOCKED', \trim((string) $ready));

            try {
                MigrationLock::run($db, 'razy_migrations', 'vendor/tricky', 0, static function (): void {
                });
                $this->fail('Expected cross-process flock contention on mode=memory.sqlite');
            } catch (DatabaseException $e) {
                $this->assertStringContainsString('migration lock', \strtolower($e->getMessage()));
            }

            \fwrite($pipes[0], "GO\n");
            \fclose($pipes[0]);
            $pipes[0] = null;
            $done = $this->readLineWithTimeout($pipes[1], 10.0);
            $this->assertSame('DONE', \trim((string) $done));
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            \proc_close($proc);
            $proc = null;
        } finally {
            if (\is_resource($proc)) {
                @\proc_terminate($proc);
                @\proc_close($proc);
            }
        }

        // 2. file:/path, file:///path, file://localhost/path, and SQLite last-mode / untrimmed-key
        //    queries that actually open the file all resolve to the same canonical file.
        $plainReal = \realpath($trickyPath);
        foreach ([
            $trickyPath,
            'file:' . $trickyPath,
            'file://' . $trickyPath,
            'file://localhost' . $trickyPath,
            'file:' . $trickyPath . '?mode=memory&mode=rw',
            'file:' . $trickyPath . '?mode=memory&mode=rwc',
            'file:' . $trickyPath . '?mode=memory&mode=ro',
            'file:' . $trickyPath . '?mode =memory',
            'file:' . $trickyPath . '?mode = memory',
            'file:' . $trickyPath . "?mode\t=memory",
        ] as $variant) {
            $variantDb = $this->fileDb($variant);
            $this->assertSame($plainReal, MigrationLock::resolveSqliteFilePath($variantDb), "URI variant failed: {$variant}");
        }

        // 2b. Cross-process flock exclusion holds between plain path and mode=memory&mode=rw / mode =memory.
        $proc2 = \proc_open([PHP_BINARY, $workerScript, $trickyPath], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        $this->assertIsResource($proc2);
        try {
            $ready2 = $this->readLineWithTimeout($pipes2[1], 10.0);
            $this->assertSame('LOCKED', \trim((string) $ready2));

            foreach ([
                'file:' . $trickyPath . '?mode=memory&mode=rw',
                'file:' . $trickyPath . '?mode =memory',
            ] as $trickyUri) {
                $uriDb = $this->fileDb($trickyUri);
                try {
                    MigrationLock::run($uriDb, 'razy_migrations', 'vendor/tricky', 0, static function (): void {
                    });
                    $this->fail("Expected cross-process flock contention for {$trickyUri}");
                } catch (DatabaseException $e) {
                    $this->assertStringContainsString('migration lock', \strtolower($e->getMessage()));
                }
            }

            \fwrite($pipes2[0], "GO\n");
            \fclose($pipes2[0]);
            $pipes2[0] = null;
            $done2 = $this->readLineWithTimeout($pipes2[1], 10.0);
            $this->assertSame('DONE', \trim((string) $done2));
            \fclose($pipes2[1]);
            \fclose($pipes2[2]);
            \proc_close($proc2);
            $proc2 = null;
        } finally {
            if (\is_resource($proc2)) {
                @\proc_terminate($proc2);
                @\proc_close($proc2);
            }
        }

        // 3. Genuine in-memory URIs resolve to null.
        foreach ([
            ':memory:',
            'file::memory:',
            'file:memdb1?mode=memory&cache=shared',
            'file:' . $trickyPath . '?mode=rw&mode=memory',
        ] as $memVariant) {
            $memDb = $this->fileDb($memVariant);
            $this->assertNull(MigrationLock::resolveSqliteFilePath($memDb), "Memory URI misclassified: {$memVariant}");
        }
    }

    // ── Real PostgreSQL dual-connection test (when PG is configured) ─

    public function testPostgresRealDualConnectionAdvisoryLockContentionAndRelease(): void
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

        $suffix = \bin2hex(\random_bytes(4));
        $scopeA = 'lock/pg_a_' . $suffix;
        $scopeB = 'lock/pg_b_' . $suffix;
        $tableA = 'razy_lock_pga_' . $suffix;
        $tableB = 'razy_lock_pgb_' . $suffix;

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
        } finally {
            unset(
                $GLOBALS['__razy_pg_db2'],
                $GLOBALS['__razy_pg_scope_a'],
                $GLOBALS['__razy_pg_scope_b'],
                $GLOBALS['__razy_pg_dir_a2'],
                $GLOBALS['__razy_pg_dir_b'],
                $GLOBALS['__razy_pg_contend_err'],
                $GLOBALS['__razy_pg_other_applied'],
            );

            $pdo = $db1->getDBAdapter();
            if ($pdo instanceof PDO) {
                @$pdo->exec("DROP TABLE IF EXISTS \"{$tableA}\"");
                @$pdo->exec("DROP TABLE IF EXISTS \"{$tableA}_2\"");
                @$pdo->exec("DROP TABLE IF EXISTS \"{$tableB}\"");
                @$pdo->exec('DELETE FROM "' . MigrationManager::TRACKING_TABLE . '" WHERE scope IN (' . $pdo->quote($scopeA) . ', ' . $pdo->quote($scopeB) . ')');
                @$pdo->exec('DELETE FROM "' . MigrationManager::MANIFEST_TABLE . '" WHERE scope IN (' . $pdo->quote($scopeA) . ', ' . $pdo->quote($scopeB) . ')');
            }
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
            '--lock-timeout=99999999999999999999',
        ];

        foreach ($invalidArgs as $flag) {
            [$exitCode, $output] = $this->runMigrateCli(['nonexistent_dist', $flag]);
            $this->assertNotSame(0, $exitCode, "Expected non-zero exit for {$flag}");
            $this->assertStringContainsString('[ERROR]', $output, "Expected [ERROR] output for {$flag}");
            $this->assertStringContainsString('--lock-timeout', $output, "Expected --lock-timeout mention for {$flag}");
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

    // ── Helpers ───────────────────────────────────────────────────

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
        $deadline = \microtime(true) + $timeoutSeconds;
        $buffer = '';

        while (\microtime(true) < $deadline) {
            $remaining = $deadline - \microtime(true);
            $sec = (int) \floor($remaining);
            $usec = (int) (($remaining - $sec) * 1_000_000);
            $read = [$stream];
            $write = null;
            $except = null;

            $ready = @\stream_select($read, $write, $except, \max(0, $sec), \max(0, $usec));
            if ($ready === false || $ready === 0) {
                continue;
            }

            $chunk = \fgets($stream);
            if ($chunk === false) {
                return $buffer !== '' ? $buffer : null;
            }
            $buffer .= $chunk;
            if (\str_contains($buffer, "\n")) {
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

    private function databaseWithFakeDriver(string $driverType, RecordingLockPdo $pdo): Database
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

    public function inTransaction(): bool
    {
        return false;
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    public function recordExecution(string $sql, array $bindings): mixed
    {
        $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

        $upper = \strtoupper($sql);
        if (\str_contains($upper, 'UNLOCK') || \str_contains($upper, 'RELEASE_LOCK')) {
            if ($this->throwOnUnlock) {
                throw new RuntimeException('simulated unlock error');
            }

            return 1;
        }

        if ($this->throwConnectionLossOnNextNonLock && !\str_contains($upper, 'LOCK')) {
            $this->throwConnectionLossOnNextNonLock = false;
            $e = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            $e->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

            throw $e;
        }

        if ($this->tryLockQueue !== []) {
            return \array_shift($this->tryLockQueue);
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

    private string $type = 'pgsql';

    public function getType(): string
    {
        return $this->type;
    }

    public function isConnectionLoss(PDOException $e): bool
    {
        return $this->type === 'mysql' && ($e->errorInfo[1] ?? null) === 2006;
    }

    public function reconnect(): bool
    {
        ++self::$reconnectCalls;
        $this->adapter = new RecordingLockPdo([]);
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
