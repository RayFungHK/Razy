<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\MigrationLock;
use Razy\Database\MigrationManager;
use Razy\Exception\DatabaseException;
use RuntimeException;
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
 *    (Migration::isTransactional(), the 'atomic' and 'state' status keys, the
 *    razy_migration_attempts table), the proposal defines it and the comment
 *    says so.
 *
 * ISOLATION. Nothing here touches a database object that existed before the
 * run. Every test creates its own database with a random name
 * (rzg1_<16 hex>), connects to that database only, and drops it again. The
 * existing database named by RAZY_TEST_PGSQL_DB is used for one thing: running
 * CREATE DATABASE / DROP DATABASE for the generated name. Table names such as
 * rz_demo_a are only ever created inside the generated database, so there is
 * no fixed-name DROP or DELETE against anything shared. If the generated name
 * already exists, or the connection does not report the generated name as its
 * current database, the test aborts and drops nothing. Failure messages never
 * contain host, port, user, password or DSN.
 */
#[CoversNothing]
#[Group('migration-atomicity')]
class MigrationAtomicityTest extends TestCase
{
    private const SCOPE = 'rz_demo/atomic';

    private const FILE = '2026_12_19_000001_RzDemo';

    private const ATTEMPTS = 'razy_migration_attempts';

    /** Name pattern of the databases this class creates; the only names it will ever drop. */
    private const ISOLATED_NAME = '/^rzg1_[0-9a-f]{16}$/D';

    /** @var list<string> */
    private array $tempDirs = [];

    private Database $db;

    private PDO $pdo;

    /** Connection to the pre-existing database, used for CREATE/DROP DATABASE of the generated name only. */
    private ?Database $admin = null;

    /** Name of the database this test created, or null while none exists. */
    private ?string $isolated = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!\str_contains($this->name(), 'Sqlite')) {
            $this->createIsolatedDatabase();
            $this->db = $this->postgres($this->isolated);
            $this->pdo = $this->db->getDBAdapter();
            $this->assertSame(
                $this->isolated,
                $this->pdo->query('SELECT current_database()')->fetchColumn(),
                'refusing to run: the connection is not the isolated database',
            );
            foreach (['razy_migrations', 'razy_migration_meta', self::ATTEMPTS, 'rz_demo_a', 'rz_demo_b'] as $name) {
                $this->assertFalse($this->tableExists($name), 'refusing to run: an object named like a fixture already exists');
            }
        }
    }

    protected function tearDown(): void
    {
        unset($this->pdo, $this->db);
        $this->dropIsolatedDatabase();
        foreach (\array_reverse($this->tempDirs) as $dir) {
            foreach (\array_diff(\scandir($dir) ?: [], ['.', '..']) as $file) {
                @\unlink("{$dir}/{$file}");
            }
            @\rmdir($dir);
        }
        $this->tempDirs = [];
        unset($GLOBALS['__razy_atomic_peer'], $GLOBALS['__razy_atomic_saw'], $GLOBALS['__razy_atomic_pid'], $GLOBALS['__razy_atomic_kill']);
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

    // §2 of the proposal, files and statements: all or nothing inside a transaction that definitely rolled back.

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
        // After a COMPLETE rollback the file is an ordinary pending one (no half-applied state to report).
        $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: complete rollback = plain pending');
        $this->assertSame([], $this->attempts(), 'CONTRACT: the intent record is removed after a definite rollback');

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

        $this->expectFailure($manager, 'rollback');

        $this->assertTrue($this->tableExists('rz_demo_a'), 'CONTRACT: down() and the row removal are one unit');
        $this->assertSame(1, $this->ledgerRows());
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
        $GLOBALS['__razy_atomic_peer'] = $this->postgres($this->isolated);
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . $this->peerQuery("SELECT to_regclass('public.rz_demo_a')::text"),
        ));

        $this->assertSame([self::FILE], $manager->migrate());

        $this->assertSame([null], $GLOBALS['__razy_atomic_saw'], 'CONTRACT: one transaction, so nobody sees the first statement early');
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
        $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: nothing escaped the transaction, so plain pending');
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
        $this->assertSame([], $this->attempts(), 'CONTRACT: the server refused it inside the transaction, a definite rollback');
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
        $this->assertSame([], $this->attempts(), 'CONTRACT: the intent record is removed in the same transaction as the ledger row');
        $row = $manager->getStatus()[0];
        $this->assertTrue($row['applied']);
        // API defined by the proposal: the status row carries the execution mode.
        $this->assertFalse($row['atomic'] ?? null, 'CONTRACT: the opt-out is visible in status, never silent');
    }

    // §4 of the proposal: a runaway transaction boundary, an intent record that survives a crash, manual review.

    #[Group('rz-g1-contract')]
    public function testContractATransactionControlStatementIsRefusedBeforeItIsSent(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->raw('COMMIT'),
        ));

        $e = $this->expectFailure($manager);

        $this->assertStringContainsString('transaction', $e->getMessage(), 'CONTRACT: named refusal');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: COMMIT was never sent, so the CREATE TABLE rolled back with the file');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame([], $this->attempts(), 'CONTRACT: a definite rollback leaves no record to review');
        $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null);
    }

    #[Group('rz-g1-contract')]
    public function testContractAnIntentRecordIsCommittedBeforeTheFileRunsAndRemovedWithTheLedgerRow(): void
    {
        $this->requireContract();
        $GLOBALS['__razy_atomic_peer'] = $this->postgres($this->isolated);
        $manager = $this->manager($this->migrationDir(
            $this->peerQuery("SELECT direction || '/' || phase FROM razy_migration_attempts WHERE scope = '" . self::SCOPE . "'")
            . $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
        ));

        $this->assertSame([self::FILE], $manager->migrate());

        $this->assertSame(['up/started'], $GLOBALS['__razy_atomic_saw'], 'CONTRACT: another session sees a committed intent record while the file runs');
        $this->assertSame(1, $this->ledgerRows());
        $this->assertSame([], $this->attempts(), 'CONTRACT: removed in the same transaction that inserts the ledger row');
    }

    #[Group('rz-g1-contract')]
    public function testContractADirectPdoCommitIsDetectedAndBlocksTheFileForManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$schema->getDatabase()->getDBAdapter()->exec('COMMIT');\n",
        );
        $manager = $this->manager($dir);

        $this->expectFailure($manager);

        $this->assertSame(0, $this->ledgerRows(), 'CONTRACT: never recorded as applied');
        $this->assertTrue($this->tableExists('rz_demo_a'), 'residual: what ran before the COMMIT is committed; it cannot be promised undone');
        $this->assertSame(['up/manual_review/atomic'], $this->attempts(), 'CONTRACT: independent record flips to manual review');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null);
        $this->assertFalse($this->db->inTransaction(), 'the manager leaves no transaction level behind');
        $e = $this->expectFailure($this->manager($dir));
        $this->assertStringContainsString('manual review', $e->getMessage(), 'CONTRACT: automatic re-run is blocked');
    }

    #[Group('rz-g1-contract')]
    public function testContractACommitThatReopensATransactionIsStillDetected(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            '$pdo = $schema->getDatabase()->getDBAdapter();' . "\n"
            . "\$pdo->exec('COMMIT');\n\$pdo->exec('BEGIN');\n"
            . $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
        ));

        $this->expectFailure($manager);

        $this->assertSame(0, $this->ledgerRows(), 'CONTRACT: PDO::inTransaction() is true again, a transaction-id witness still catches it');
        $this->assertSame(['up/manual_review/atomic'], $this->attempts());
        $this->assertFalse($this->tableExists('rz_demo_a'), 'the reopened transaction is rolled back');
        $this->assertFalse($this->pdo->inTransaction(), 'and nothing is left open');
    }

    #[Group('rz-g1-contract')]
    public function testContractALostConnectionDuringAnAtomicFileLeavesNothingAndTheNextRunApplies(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir));
        $fresh = $this->reconnect($dir);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the server rolled the file back with the connection');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: the record written before the work survived the crash');
        $this->assertSame('pending', $fresh->getStatus()[0]['state'] ?? null, 'nothing was committed, so not blocked');
        $this->assertSame([self::FILE], $fresh->migrate(), 'CONTRACT: the next run clears the record under the lock and applies');
        $this->assertSame([], $this->attempts());
        $this->assertTrue($this->tableExists('rz_demo_a'));
    }

    #[Group('rz-g1-contract')]
    public function testContractALostConnectionDuringADeclaredNonTransactionalFileRequiresManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->killBackend() . $this->raw('SELECT 1'),
            extra: 'public function isTransactional(): bool { return false; }',
        );
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir));
        $fresh = $this->reconnect($dir);

        $this->assertTrue($this->tableExists('rz_demo_a'), 'a non-transactional statement stays committed');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame(['up/started/direct'], $this->attempts(), 'CONTRACT: the record existed before the first statement ran');
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: progress unknown, so review, not pending');
        $e = $this->expectFailure($fresh);
        $this->assertStringContainsString('manual review', $e->getMessage());
    }

    #[Group('rz-g1-contract')]
    public function testContractALostConnectionAfterARunawayCommitRequiresManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$schema->getDatabase()->getDBAdapter()->exec('COMMIT');\n"
            . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir));
        $fresh = $this->reconnect($dir);

        $this->assertTrue($this->tableExists('rz_demo_a'), 'committed by the runaway COMMIT');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame(['up/in_transaction/atomic'], $this->attempts(), 'CONTRACT: the in-transaction marker committed with the work, so a crash is still decidable');
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh)->getMessage());
    }

    #[Group('rz-g1-contract')]
    public function testContractALostConnectionDuringDownLeavesTheFileAppliedAndTheNextRollbackWorks(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a') . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->assertSame([self::FILE], $this->manager($dir)->migrate());
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir), 'rollback');
        $fresh = $this->reconnect($dir);

        $this->assertTrue($this->tableExists('rz_demo_a'), 'CONTRACT: the down() transaction rolled back with the connection');
        $this->assertSame(1, $this->ledgerRows());
        $this->assertSame(['down/started/atomic'], $this->attempts());
        $this->assertSame('applied', $fresh->getStatus()[0]['state'] ?? null, 'nothing was committed, so still plainly applied');
        $this->assertSame([self::FILE], $fresh->rollback(), 'CONTRACT: the next rollback clears the record under the lock and runs');
        $this->assertFalse($this->tableExists('rz_demo_a'));
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame([], $this->attempts());
    }

    #[Group('rz-g1-contract')]
    public function testContractAnInterruptedNonTransactionalDownRequiresManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a') . $this->killBackend() . $this->raw('SELECT 1'),
            extra: 'public function isTransactional(): bool { return false; }',
        );
        $this->assertSame([self::FILE], $this->manager($dir)->migrate());
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir), 'rollback');
        $fresh = $this->reconnect($dir);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'the DROP stayed committed');
        $this->assertSame(1, $this->ledgerRows(), 'and the row still says applied');
        $this->assertSame(['down/started/direct'], $this->attempts());
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh, 'rollback')->getMessage());
    }

    #[Group('rz-g1-contract')]
    public function testContractAConnectionLostDuringCommitIsDecidedByTheLedgerAndTheRecord(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'));
        $manager = $this->manager($dir);
        $manager->ensureTrackingTable();
        // A deferred constraint trigger runs inside COMMIT, before it is final, and ends the session: the client
        // sees a lost connection with the outcome unknown; the server rolled the transaction back.
        $this->pdo->exec(
            'CREATE FUNCTION rz_demo_die() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN '
            . 'PERFORM pg_terminate_backend(pg_backend_pid()); PERFORM pg_sleep(2); RETURN NULL; END $$',
        );
        $this->pdo->exec('CREATE CONSTRAINT TRIGGER rz_demo_die AFTER INSERT ON razy_migrations DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION rz_demo_die()');

        $this->expectAnyFailure($manager);
        $fresh = $this->reconnect($dir);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: no ledger row and no effect, read from the database, not guessed');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame(['up/started/atomic'], $this->attempts());
        $this->pdo->exec('DROP TRIGGER rz_demo_die ON razy_migrations');
        $this->assertSame('pending', $fresh->getStatus()[0]['state'] ?? null);
        $this->assertSame([self::FILE], $fresh->migrate());
        $this->assertSame([], $this->attempts());
    }

    // §7 of the proposal: status is read-only; every state transition takes the runner lock.

    #[Group('rz-g1-contract')]
    public function testContractStatusNeverModifiesTheDatabase(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')));

        $status = $manager->getStatus();
        $manager->verifyChecksums();

        $this->assertFalse($this->tableExists('razy_migrations'), 'CONTRACT: the status path creates no table');
        $this->assertFalse($this->tableExists('razy_migration_meta'));
        $this->assertFalse($this->tableExists(self::ATTEMPTS));
        $this->assertFalse($status[0]['applied']);
        $this->assertSame('pending', $status[0]['state'] ?? null);
    }

    #[Group('rz-g1-contract')]
    public function testContractAnInterruptedRecordIsOnlyClearedWhileHoldingTheRunnerLock(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->armKiller();
        $this->expectAnyFailure($this->manager($dir));
        $fresh = $this->reconnect($dir);
        $this->assertSame(['up/started/atomic'], $this->attempts());

        $holder = $this->postgres($this->isolated);
        [$k1, $k2] = MigrationLock::postgresKeyPair('razy_migrations', self::SCOPE);
        $holder->getDBAdapter()->exec("SELECT pg_advisory_lock({$k1}, {$k2})");
        try {
            $this->assertSame('running', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: a held lock plus an open record reads as running');
            $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: status changes nothing');
            $this->expectFailure($fresh);
            $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: without the lock the record is not touched');
        } finally {
            $holder->getDBAdapter()->exec("SELECT pg_advisory_unlock({$k1}, {$k2})");
        }

        $this->assertSame('pending', $fresh->getStatus()[0]['state'] ?? null);
        $this->assertSame([self::FILE], $fresh->migrate());
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function requireContract(): void
    {
        if (\getenv('RAZY_RZ_G1_CONTRACT') !== '1') {
            $this->markTestSkipped('RZ-G1 contract: fails on the current code. Set RAZY_RZ_G1_CONTRACT=1 to run it.');
        }
    }

    /**
     * Read the harness variables with strict parsing. A value that does not match is a test failure whose message
     * never repeats the value.
     *
     * @return array{host: string, port: int, admin: string, username: string, password: string}
     */
    private function settings(): array
    {
        $host = \getenv('RAZY_TEST_PGSQL_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('RAZY_TEST_PGSQL_HOST not set');
        }
        $port = \getenv('RAZY_TEST_PGSQL_PORT') ?: '5432';
        $admin = \getenv('RAZY_TEST_PGSQL_DB') ?: 'razy_test';
        $user = \getenv('RAZY_TEST_PGSQL_USER') ?: 'razy';
        $password = \getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy';

        $valid = \preg_match('#^[A-Za-z0-9._:/-]{1,200}$#D', $host) === 1
            && \preg_match('/^[0-9]{1,5}$/D', $port) === 1 && (int) $port >= 1 && (int) $port <= 65535
            && \preg_match('/^[A-Za-z0-9_.-]{1,63}$/D', $admin) === 1
            && \preg_match('/^[A-Za-z0-9_.-]{1,63}$/D', $user) === 1;
        if (!$valid) {
            $this->fail('a RAZY_TEST_PGSQL_* value has an unsupported format (values are never printed)');
        }

        return ['host' => $host, 'port' => (int) $port, 'admin' => $admin, 'username' => $user, 'password' => $password];
    }

    private function postgres(string $database): Database
    {
        $s = $this->settings();
        $db = new Database('rz_demo_atomic_' . \bin2hex(\random_bytes(4)));
        $connected = $db->connectWithDriver('pgsql', [
            'host' => $s['host'],
            'port' => $s['port'],
            'database' => $database,
            'username' => $s['username'],
            'password' => $s['password'],
        ]);
        if (!$connected) {
            $this->fail('could not connect to the test PostgreSQL (connection details are never printed)');
        }
        $db->getDBAdapter()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        return $db;
    }

    /** Create the one database this test works in. Aborts, dropping nothing, when the generated name is taken. */
    private function createIsolatedDatabase(): void
    {
        $admin = $this->postgres($this->settings()['admin']);
        $pdo = $admin->getDBAdapter();
        $name = 'rzg1_' . \bin2hex(\random_bytes(8));
        $this->assertSame(1, \preg_match(self::ISOLATED_NAME, $name));

        $stmt = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $stmt->execute([$name]);
        if ($stmt->fetchColumn() !== false) {
            $this->fail('refusing to run: the generated database name already exists (nothing was dropped)');
        }
        try {
            $pdo->exec('CREATE DATABASE "' . $name . '"');
        } catch (PDOException) {
            $this->markTestSkipped('the test role cannot create a database (CREATEDB is required)');
        }
        $this->admin = $admin;
        $this->isolated = $name;
    }

    /** Drop the database this test created, and only that: the name must match the generated pattern. */
    private function dropIsolatedDatabase(): void
    {
        $name = $this->isolated;
        $admin = $this->admin;
        $this->isolated = null;
        $this->admin = null;
        unset($GLOBALS['__razy_atomic_peer']);
        if ($name === null || $admin === null || \preg_match(self::ISOLATED_NAME, $name) !== 1) {
            return;
        }

        $pdo = $admin->getDBAdapter();
        for ($try = 0; $try < 40; ++$try) {
            try {
                $pdo->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)');

                return;
            } catch (PDOException) {
                \usleep(100_000);
            }
        }

        throw new RuntimeException("could not drop the isolated test database {$name}; drop it by hand");
    }

    /** Replace the (possibly killed) session with a new one on the same isolated database and return a manager on it. */
    private function reconnect(string $dir): MigrationManager
    {
        unset($this->pdo, $this->db);
        $this->db = $this->postgres($this->isolated);
        $this->pdo = $this->db->getDBAdapter();
        $GLOBALS['__razy_atomic_kill'] = false;

        return $this->manager($dir);
    }

    private function manager(string $dir): MigrationManager
    {
        $manager = new MigrationManager($this->db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($dir);

        return $manager;
    }

    /** Run migrate() or rollback() and return the DatabaseException it must raise. */
    private function expectFailure(MigrationManager $manager, string $method = 'migrate'): DatabaseException
    {
        try {
            $manager->{$method}();
        } catch (DatabaseException $e) {
            return $e;
        }

        $this->fail("{$method}() was expected to fail");
    }

    /** Same, for a failure that may surface as any Throwable (a lost connection is not always wrapped). */
    private function expectAnyFailure(MigrationManager $manager, string $method = 'migrate'): Throwable
    {
        try {
            $manager->{$method}();
        } catch (Throwable $e) {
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

    /** Peer session and the PID of the session under test, so a migration file can end its own connection. */
    private function armKiller(): void
    {
        $GLOBALS['__razy_atomic_peer'] = $this->postgres($this->isolated);
        $GLOBALS['__razy_atomic_pid'] = (int) $this->pdo->query('SELECT pg_backend_pid()')->fetchColumn();
        $GLOBALS['__razy_atomic_kill'] = true;
    }

    /** PHP for a migration file body: end the session under test (when armed) and let the server notice. */
    private function killBackend(): string
    {
        return 'if (!empty($GLOBALS[\'__razy_atomic_kill\'])) {' . "\n"
            . '    $GLOBALS[\'__razy_atomic_peer\']->getDBAdapter()->exec(\'SELECT pg_terminate_backend(\' . (int) $GLOBALS[\'__razy_atomic_pid\'] . \')\');' . "\n"
            . '    \usleep(300000);' . "\n"
            . "}\n";
    }

    /** PHP for a migration file body: run one single-column query on the peer session and keep the result. */
    private function peerQuery(string $sql): string
    {
        return 'try { $GLOBALS[\'__razy_atomic_saw\'] = $GLOBALS[\'__razy_atomic_peer\']->getDBAdapter()->query('
            . \var_export($sql, true) . ')->fetchAll(\PDO::FETCH_COLUMN); } catch (\Throwable) { $GLOBALS[\'__razy_atomic_saw\'] = \'unreadable\'; }' . "\n";
    }

    private function raw(string $sql): string
    {
        return '$schema->raw(' . \var_export($sql, true) . ");\n";
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare("SELECT to_regclass('public.' || quote_ident(?)) IS NOT NULL");
        $stmt->execute([$table]);

        return $stmt->fetchColumn() === true;
    }

    private function ledgerRows(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM razy_migrations WHERE scope = ?');
        $stmt->execute([self::SCOPE]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Rows of the proposal's intent-record table as "direction/phase/atomic|direct", or null while the table does
     * not exist (the current code).
     *
     * @return list<string>|null
     */
    private function attempts(): ?array
    {
        if (!$this->tableExists(self::ATTEMPTS)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT direction || '/' || phase || '/' || CASE WHEN atomic THEN 'atomic' ELSE 'direct' END "
            . 'FROM razy_migration_attempts WHERE scope = ? ORDER BY migration, direction',
        );
        $stmt->execute([self::SCOPE]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function makeDir(): string
    {
        $dir = \sys_get_temp_dir() . '/razy_atomic_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o700, true);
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
}
