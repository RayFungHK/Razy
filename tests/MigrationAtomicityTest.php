<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\MigrationManager;
use Razy\Exception\DatabaseException;
use Throwable;

/**
 * Minimal reproduction for the migration atomicity gap (proposal:
 * docs/proposals/atomic-migration-files.md).
 *
 * Today a migration file's up() runs statement by statement outside any
 * transaction, and its ledger row is written afterwards in a second step. A
 * failure in between leaves earlier statements committed with no ledger row,
 * and the file stays pending forever.
 *
 * The class has two kinds of test, both on real PostgreSQL (the lock test's
 * RAZY_TEST_PGSQL_HOST harness; skipped without it) and both using generic
 * objects only (rz_demo_a, rz_demo_b):
 *
 *  - testToday*: CHARACTERISATION. Passes on the current code and pins the
 *    defect. The implementation change turns each one into its contract
 *    counterpart below and deletes it.
 *  - testContract*: CONTRACT. Encodes the desired behaviour. It FAILS on the
 *    current code, so it is skipped unless RAZY_RZ_G1_CONTRACT=1 keeps the
 *    suite green until the change lands. Run:
 *        RAZY_RZ_G1_CONTRACT=1 RAZY_TEST_PGSQL_HOST=... vendor/bin/phpunit \
 *            tests/MigrationAtomicityTest.php
 *    Every assertion in a testContract* method is a contract assertion.
 *    Where a contract assertion names an API that does not exist yet
 *    (Migration::isTransactional(), the 'atomic' and 'state' status keys),
 *    the proposal defines it and the comment says so.
 */
#[CoversNothing]
#[Group('migration-atomicity')]
class MigrationAtomicityTest extends TestCase
{
    private const SCOPE = 'rz_demo/atomic';

    private const FILE = '2026_12_19_000001_RzDemo';

    /** @var list<string> */
    private array $tempDirs = [];

    private Database $db;

    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        if (!\str_contains($this->name(), 'Sqlite')) {
            $this->db = $this->postgres();
            $this->pdo = $this->db->getDBAdapter();
            $this->cleanup();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->cleanup();
        }
        foreach (\array_reverse($this->tempDirs) as $dir) {
            foreach (\array_diff(\scandir($dir) ?: [], ['.', '..']) as $file) {
                @\unlink("{$dir}/{$file}");
            }
            @\rmdir($dir);
        }
        $this->tempDirs = [];
        unset($GLOBALS['__razy_atomic_peer'], $GLOBALS['__razy_atomic_peer_saw']);
        parent::tearDown();
    }

    // ── Characterisation: what the current code does (passes today) ──

    public function testTodayAFailingSecondStatementLeavesTheFirstCommittedAndUnrecorded(): void
    {
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        ));

        try {
            $manager->migrate();
            $this->fail('the second statement must fail');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('rz_demo_missing', $e->getMessage());
        }

        $this->assertTrue($this->tableExists('rz_demo_a'), 'defect: the first statement stayed committed');
        $this->assertSame(0, $this->ledgerRows(), 'defect: no ledger row');
        $this->assertFalse($manager->getStatus()[0]['applied'], 'defect: the file reports pending, not half-applied');

        try {
            $manager->migrate();
            $this->fail('the retry cannot succeed');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage(), 'defect: the retry is stuck on the leftover');
        }
    }

    public function testTodayALedgerWriteFailureLeavesTheWholeFileCommittedWithNoRow(): void
    {
        $manager = $this->manager($this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')));
        $this->refuseLedgerRow($manager);

        try {
            $manager->migrate();
            $this->fail('the ledger insert must fail');
        } catch (DatabaseException) {
            // expected
        }

        $this->assertTrue($this->tableExists('rz_demo_a'), 'defect: up() is fully committed');
        $this->assertSame(0, $this->ledgerRows(), 'defect: and nothing records it');
        $this->assertFalse($manager->getStatus()[0]['applied']);
    }

    public function testTodayAFailingDownLeavesEarlierDownStatementsCommittedAndTheRowInPlace(): void
    {
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a') . $this->raw('DROP TABLE rz_demo_missing'),
        );
        $manager = $this->manager($dir);
        $this->assertSame([self::FILE], $manager->migrate());

        try {
            $manager->rollback();
            $this->fail('down() must fail');
        } catch (DatabaseException) {
            // expected
        }

        $this->assertFalse($this->tableExists('rz_demo_a'), 'defect: the first down statement stayed committed');
        $this->assertSame(1, $this->ledgerRows(), 'defect: the row still claims the file is applied');
    }

    public function testTodaySqliteIsAlsoNotAtomicAndStaysPending(): void
    {
        $directory = $this->makeDir();
        $sqlite = new Database('rz_demo_sqlite');
        $this->assertTrue($sqlite->connectWithDriver('sqlite', ['database' => $directory . '/demo.sqlite']));
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        );
        $manager = new MigrationManager($sqlite, self::SCOPE, lockTimeout: 0);
        $manager->addPath($dir);

        try {
            $manager->migrate();
            $this->fail('the second statement must fail');
        } catch (DatabaseException) {
            // expected
        }

        $this->assertTrue($sqlite->isTableExists('rz_demo_a'));
        $this->assertSame([], $manager->getApplied());
    }

    // ── Contract: the desired behaviour (fails today; opt in to run) ─

    #[Group('rz-g1-contract')]
    public function testContractAFailingSecondStatementLeavesNothingBehindAndTheRetrySucceeds(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        );
        $manager = $this->manager($dir);

        $this->expectFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the file is all or nothing');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertFalse($manager->getStatus()[0]['applied']);

        // Fix the file and retry: it applies (nothing is stuck on a leftover).
        $this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'), dir: $dir);
        $this->assertSame([self::FILE], $this->manager($dir)->migrate(), 'CONTRACT: retry applies cleanly');
        $this->assertTrue($this->tableExists('rz_demo_a'));
        $this->assertSame(1, $this->ledgerRows());
    }

    #[Group('rz-g1-contract')]
    public function testContractALedgerWriteFailureRollsTheWholeFileBack(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')));
        $this->refuseLedgerRow($manager);

        $this->expectFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: up() and its ledger row are one unit');
        $this->assertSame(0, $this->ledgerRows());

        $this->pdo->exec('ALTER TABLE razy_migrations DROP CONSTRAINT rz_demo_refuse');
        $this->assertSame([self::FILE], $manager->migrate(), 'CONTRACT: retry after the ledger recovers');
        $this->assertTrue($this->tableExists('rz_demo_a'));
    }

    #[Group('rz-g1-contract')]
    public function testContractAFailingDownRollsEarlierDownStatementsBackAndKeepsTheRow(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a') . $this->raw('DROP TABLE rz_demo_missing'),
        ));
        $this->assertSame([self::FILE], $manager->migrate());

        $this->expectFailure($manager, 'rollback');

        $this->assertTrue($this->tableExists('rz_demo_a'), 'CONTRACT: a failed down() undoes its own statements');
        $this->assertSame(1, $this->ledgerRows(), 'CONTRACT: and the row stays');
    }

    #[Group('rz-g1-contract')]
    public function testContractALedgerDeleteFailureRollsTheDownBack(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a'),
        ));
        $this->assertSame([self::FILE], $manager->migrate());
        $this->pdo->exec(
            'CREATE FUNCTION rz_demo_refuse_delete() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION \'rz_demo_refuse\'; END $$',
        );
        $this->pdo->exec('CREATE TRIGGER rz_demo_refuse_delete BEFORE DELETE ON razy_migrations FOR EACH ROW EXECUTE FUNCTION rz_demo_refuse_delete()');

        try {
            $this->expectFailure($manager, 'rollback');

            $this->assertTrue($this->tableExists('rz_demo_a'), 'CONTRACT: down() and the row removal are one unit');
            $this->assertSame(1, $this->ledgerRows());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS rz_demo_refuse_delete ON razy_migrations');
            $this->pdo->exec('DROP FUNCTION IF EXISTS rz_demo_refuse_delete()');
        }
    }

    #[Group('rz-g1-contract')]
    public function testContractEarlierFilesStayAppliedWhenALaterFileFails(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'));
        $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)') . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
            name: '2026_12_19_000002_RzDemoSecond',
            dir: $dir,
        );
        $manager = $this->manager($dir);

        $this->expectFailure($manager);

        $this->assertTrue($this->tableExists('rz_demo_a'), 'the unit is the file, not the batch: the first file stays applied');
        $this->assertSame(1, $this->ledgerRows());
        $this->assertFalse($this->tableExists('rz_demo_b'), 'CONTRACT: the failing file leaves no partial state');
    }

    #[Group('rz-g1-contract')]
    public function testContractAnUncommittedFileIsInvisibleToOtherSessionsWhileItRuns(): void
    {
        $this->requireContract();
        $peer = $this->postgres();
        $GLOBALS['__razy_atomic_peer'] = $peer;
        $GLOBALS['__razy_atomic_peer_saw'] = null;
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . '$GLOBALS[\'__razy_atomic_peer_saw\'] = $GLOBALS[\'__razy_atomic_peer\']->isTableExists(\'rz_demo_a\');' . "\n",
        ));

        $this->assertSame([self::FILE], $manager->migrate());

        $this->assertFalse($GLOBALS['__razy_atomic_peer_saw'], 'CONTRACT: one transaction, so nobody sees the first statement early');
        $this->assertTrue($this->tableExists('rz_demo_a'), 'and it is visible once the file and its row commit');
    }

    #[Group('rz-g1-contract')]
    public function testContractABalancedInnerTransactionIsRolledBackWithTheFile(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            '$db = $schema->getDatabase();' . "\n"
            . '$db->beginTransaction();' . "\n"
            . $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . '$db->commit();' . "\n"
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        ));

        $this->expectFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the inner transaction is a savepoint inside the file transaction');
        $this->assertSame(0, $this->ledgerRows());
    }

    #[Group('rz-g1-contract')]
    public function testContractAFileThatOpensItsOwnPdoTransactionIsRefusedBeforeAnyStatementRuns(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            '$schema->getDatabase()->getDBAdapter()->beginTransaction();' . "\n"
            . $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . '$schema->getDatabase()->getDBAdapter()->commit();' . "\n",
        ));

        $e = $this->expectFailure($manager);

        $this->assertStringContainsString('own transaction', $e->getMessage(), 'CONTRACT: explicit refusal that names the cause');
        $this->assertFalse($this->tableExists('rz_demo_a'));
        $this->assertSame(0, $this->ledgerRows());
    }

    #[Group('rz-g1-contract')]
    public function testContractAFileThatEndsTheManagerTransactionIsNeverRecordedAsApplied(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->raw('COMMIT'),
        ));

        $e = $this->expectFailure($manager);

        $this->assertStringContainsString('transaction', $e->getMessage(), 'CONTRACT: detected after the fact, reported, never recorded as applied');
        $this->assertSame(0, $this->ledgerRows());
    }

    #[Group('rz-g1-contract')]
    public function testContractAnUndeclaredNonTransactionalStatementFailsAndRecordsNothing(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . $this->raw('CREATE INDEX CONCURRENTLY rz_demo_a_idx ON rz_demo_a (id)'),
        ));

        $this->expectFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: never silently degraded to non-atomic');
        $this->assertSame(0, $this->ledgerRows());
    }

    #[Group('rz-g1-contract')]
    public function testContractADeclaredNonTransactionalFileRunsOutsideTheTransactionAndIsVisibleInStatus(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE INDEX CONCURRENTLY rz_demo_a_idx ON rz_demo_a (id)'),
            extra: 'public function isTransactional(): bool { return false; }',
        ));
        $this->pdo->exec('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)');

        $this->assertSame([self::FILE], $manager->migrate());

        $this->assertSame(1, $this->ledgerRows());
        $row = $manager->getStatus()[0];
        $this->assertTrue($row['applied']);
        // API defined by the proposal: the status row carries the execution mode.
        $this->assertFalse($row['atomic'] ?? null, 'CONTRACT: the opt-out is visible in status, never silent');
    }

    #[Group('rz-g1-contract')]
    public function testContractAHalfAppliedNonTransactionalFileIsVisibleAndBlocksTheRunner(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
            extra: 'public function isTransactional(): bool { return false; }',
        ));

        $this->expectFailure($manager);

        // API defined by the proposal: state is applied | pending | half_applied | drift.
        $this->assertSame('half_applied', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: not reported as plain pending');
        $e = $this->expectFailure($manager);
        $this->assertStringContainsString('half-applied', $e->getMessage(), 'CONTRACT: the runner refuses until an operator resolves it');
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function requireContract(): void
    {
        if (\getenv('RAZY_RZ_G1_CONTRACT') !== '1') {
            $this->markTestSkipped('RZ-G1 contract: fails on the current code. Set RAZY_RZ_G1_CONTRACT=1 to run it.');
        }
    }

    private function postgres(): Database
    {
        $host = \getenv('RAZY_TEST_PGSQL_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('RAZY_TEST_PGSQL_HOST not set');
        }

        static $counter = 0;
        $db = new Database('rz_demo_atomic_' . (++$counter));
        $this->assertTrue($db->connectWithDriver('pgsql', [
            'host' => $host,
            'port' => (int) (\getenv('RAZY_TEST_PGSQL_PORT') ?: 5432),
            'database' => \getenv('RAZY_TEST_PGSQL_DB') ?: 'razy_test',
            'username' => \getenv('RAZY_TEST_PGSQL_USER') ?: 'razy',
            'password' => \getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy',
        ]));
        $db->getDBAdapter()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        return $db;
    }

    private function manager(string $dir): MigrationManager
    {
        $manager = new MigrationManager($this->db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($dir);

        return $manager;
    }

    /** Run migrate() or rollback() and return the failure it must raise. */
    private function expectFailure(MigrationManager $manager, string $method = 'migrate'): Throwable
    {
        try {
            $manager->{$method}();
        } catch (DatabaseException $e) {
            return $e;
        }

        $this->fail("{$method}() was expected to fail");
    }

    /** Make the ledger INSERT for FILE fail, so up() succeeds and the row write does not. */
    private function refuseLedgerRow(MigrationManager $manager): void
    {
        $manager->ensureTrackingTable();
        $this->pdo->exec('ALTER TABLE razy_migrations ADD CONSTRAINT rz_demo_refuse CHECK (migration <> \'' . self::FILE . '\') NOT VALID');
    }

    private function raw(string $sql): string
    {
        return '$schema->raw(' . \var_export($sql, true) . ");\n";
    }

    private function tableExists(string $table): bool
    {
        return $this->pdo->query("SELECT to_regclass('public.{$table}') IS NOT NULL")->fetchColumn() === true;
    }

    private function ledgerRows(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM razy_migrations WHERE scope = ?');
        $stmt->execute([self::SCOPE]);

        return (int) $stmt->fetchColumn();
    }

    private function makeDir(): string
    {
        $dir = \sys_get_temp_dir() . '/razy_atomic_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /** Write one migration file (rewrites it when $dir and $name already exist) and return its directory. */
    private function migrationDir(
        string $upBody,
        string $downBody = '',
        string $extra = '',
        string $name = self::FILE,
        ?string $dir = null,
    ): string {
        $dir ??= $this->makeDir();
        \file_put_contents("{$dir}/{$name}.php", "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . "    public function up(\\Razy\\Database\\SchemaBuilder \$schema): void\n    {\n{$upBody}    }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void\n    {\n{$downBody}    }\n"
            . "    {$extra}\n};\n");

        return $dir;
    }

    private function cleanup(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo->exec('DROP TRIGGER IF EXISTS rz_demo_refuse_delete ON razy_migrations');
        $this->pdo->exec('DROP FUNCTION IF EXISTS rz_demo_refuse_delete()');
        foreach (['rz_demo_a', 'rz_demo_b'] as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS \"{$table}\"");
        }
        $exists = $this->pdo->query("SELECT to_regclass('razy_migrations') IS NOT NULL")->fetchColumn() === true;
        if ($exists) {
            $this->pdo->exec('ALTER TABLE razy_migrations DROP CONSTRAINT IF EXISTS rz_demo_refuse');
            $this->pdo->prepare('DELETE FROM razy_migrations WHERE scope = ?')->execute([self::SCOPE]);
            $this->pdo->prepare('DELETE FROM razy_migration_meta WHERE scope = ?')->execute([self::SCOPE]);
        }
    }
}
