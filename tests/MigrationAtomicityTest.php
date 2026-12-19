<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\Driver;
use Razy\Database\Driver\PostgreSQL;
use Razy\Database\MigrationLock;
use Razy\Database\MigrationManager;
use Razy\Exception\DatabaseException;
use ReflectionProperty;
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
 * The class has three kinds of test. All but the SQLite one run on real
 * PostgreSQL (the lock test's RAZY_TEST_PGSQL_HOST harness; skipped without it)
 * and all use generic objects only (rz_demo_a, rz_demo_b):
 *
 *  - testToday*: CHARACTERISATION. Passes on the current code and pins the
 *    defect. The implementation change replaces each PostgreSQL one by its
 *    contract counterpart below. testTodaySqlite* is NOT replaced: it keeps
 *    pinning that atomicity is not enabled for SQLite in phase 1.
 *  - testKnownResidual* and testMechanism*: MECHANISM. They drive the
 *    proposal's protocol by hand on the current code (the intent table is
 *    created by the test, not by Razy) and PIN WHAT IS KNOWN TO BE WRONG OR
 *    UNDECIDABLE ABOUT RESIDUAL R1: that is the CURRENT behaviour, asserted as
 *    it is. They pass today. They are not contract tests, and nothing in them
 *    says R1 is fixed: a change that lets the manager tell R1 from an ordinary
 *    crash has to change them on purpose. testMechanismTheSavepointWitness*
 *    probe the failure-handler proof that proposal section 4.2 specifies. They
 *    are a hand-driven probe of PostgreSQL behaviour, not of the manager, which
 *    does not exist yet.
 *  - testContract*: CONTRACT. Encodes the desired behaviour. It FAILS on the
 *    current code, so it is skipped unless RAZY_RZ_G1_CONTRACT=1 keeps the
 *    suite green until the change lands. Run:
 *        RAZY_RZ_G1_CONTRACT=1 RAZY_TEST_PGSQL_HOST=... vendor/bin/phpunit \
 *            tests/MigrationAtomicityTest.php
 *    Every assertion in a testContract* method is a contract assertion.
 *    The opt-in set is the rz-g1-contract group, not the name prefix:
 *    testContractStatusNeverModifiesTheDatabase passes since RZ-G1 PR 1 and
 *    runs in the normal suite under its old name.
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

    /** Savepoint the proposal's atomic path sets right after the marker (§4.2 step 2). */
    private const WITNESS = 'razy_rz_g1_witness';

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
            $this->assertTrue(
                $this->isolated === $this->pdo->query('SELECT current_database()')->fetchColumn(),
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

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function witnessCases(): array
    {
        $unseen = ['inTransaction' => true, 'txidDirect' => '!25P02', 'rollbackTo' => '3B001', 'intact' => false, 'phase' => 'started', 'b' => true];

        return [
            // The ordinary failure: the proof holds, so the run may remove its own record.
            'A ordinary failing statement' => ['ordinary-failure', ['inTransaction' => true, 'txidDirect' => '!25P02', 'rollbackTo' => 'ok', 'intact' => true, 'phase' => 'started', 'b' => false]],
            'E PHP exception, no SQL error' => ['php-exception', ['inTransaction' => true, 'txidDirect' => 'T0', 'rollbackTo' => 'ok', 'intact' => true, 'phase' => 'started', 'b' => false]],
            // Every case below leaves committed work or a different transaction: the proof must fail.
            'B raw ROLLBACK, write, raw BEGIN, failing statement' => ['raw-rollback-write-begin-failure', $unseen],
            'B2 public rollback(), write, public beginTransaction(), failing statement' => ['public-rollback-write-begin-failure', $unseen],
            'C raw COMMIT, raw BEGIN, failing statement' => ['raw-commit-begin-failure', ['inTransaction' => true, 'txidDirect' => '!25P02', 'rollbackTo' => '3B001', 'intact' => false, 'phase' => 'in_transaction', 'b' => false]],
            'D raw ROLLBACK, write, failing statement (no BEGIN)' => ['raw-rollback-write-failure', ['inTransaction' => false, 'txidDirect' => 'other-txid', 'rollbackTo' => '25P01', 'intact' => false, 'phase' => 'started', 'b' => true]],
            'G file re-creates the witness savepoint in a new transaction' => ['raw-rollback-begin-same-savepoint-failure', ['inTransaction' => true, 'txidDirect' => '!25P02', 'rollbackTo' => 'ok', 'intact' => false, 'phase' => 'started', 'b' => true]],
            // A file that releases our savepoint then fails: unprovable, so manual review. A false positive by design.
            'H file releases the witness savepoint, failing statement' => ['file-releases-the-witness-failure', ['inTransaction' => true, 'txidDirect' => '!25P02', 'rollbackTo' => '3B001', 'intact' => false, 'phase' => 'started', 'b' => false]],
        ];
    }

    // N2 of the second review: the driver registry must not be a second route to a global off switch.

    /**
     * @return array<string, array{string}>
     */
    public static function driverNames(): array
    {
        return ['the built-in name pgsql' => ['pgsql'], 'a custom alias' => ['rzdemoalias']];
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

    // ── Mechanism: residual R1 and the public-API boundary route (passes today; pins what is WRONG or UNDECIDABLE) ──
    //
    // These drive §4.2 steps 1-2 of the proposal by hand with Razy's own Database API (the intent table below is
    // created here, Razy has none) and then end the transaction the way a migration file could. They assert the
    // CURRENT behaviour. R1 is NOT fixed: the record cannot tell a rollback the manager did not see, followed by
    // committed writes, from an ordinary crash. Each test fails if that ever changes, on purpose.

    public function testKnownResidualR1ARawRollbackThenAWriteThenALostConnectionLeavesStartedWithCommittedWork(): void
    {
        $this->startHandDrivenAttempt();

        $this->pdo->exec('ROLLBACK');
        $this->assertFalse($this->pdo->inTransaction(), 'the raw ROLLBACK ended the manager\'s transaction through the raw handle');
        $this->pdo->exec('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)');
        $this->loseTheConnection();

        $this->assertSame(['up/started/atomic'], $this->attempts(), 'KNOWN RESIDUAL R1, NOT FIXED: the marker rolled back, so the record reads started');
        $this->assertTrue($this->tableExists('rz_demo_b'), 'KNOWN RESIDUAL R1, NOT FIXED: and the write after the rollback is committed; the record does not show it');
    }

    public function testKnownResidualR1BAnUnbalancedPublicRollbackThenAWriteThenALostConnectionLeavesTheSameRecord(): void
    {
        $this->startHandDrivenAttempt();
        $this->assertTrue($this->db->inTransaction(), 'the manager opened the file transaction at level 1');

        // No beginTransaction() of the file's own before it: this is not a savepoint, it ends the real transaction.
        $this->db->rollback();
        $this->assertFalse($this->pdo->inTransaction(), 'the public rollback() ended the manager\'s PDO transaction (Transaction.php level 1 to 0)');
        $this->pdo->exec('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)');
        $this->loseTheConnection();

        $this->assertSame(['up/started/atomic'], $this->attempts(), 'KNOWN RESIDUAL R1, NOT FIXED, public-API route: the same record as the raw route');
        $this->assertTrue($this->tableExists('rz_demo_b'), 'KNOWN RESIDUAL R1, NOT FIXED: the write after the rollback is committed');
    }

    public function testKnownResidualR1CAnOrdinaryCrashLeavesTheSameRecordAsR1(): void
    {
        $this->startHandDrivenAttempt();

        // Nothing ended the transaction and nothing was written: the server rolls everything back with the session.
        $this->loseTheConnection();

        $this->assertSame(['up/started/atomic'], $this->attempts(), 'KNOWN LIMIT: identical to R1A and R1B; the record alone cannot tell them apart');
        $this->assertFalse($this->tableExists('rz_demo_b'), 'KNOWN LIMIT: only the database content differs, which the manager does not read');
    }

    public function testMechanismAnUnbalancedPublicCommitCommitsTheInTransactionMarker(): void
    {
        $this->startHandDrivenAttempt();

        $this->db->commit();
        $this->assertFalse($this->pdo->inTransaction(), 'the public commit() ended the manager\'s PDO transaction');
        $this->pdo->exec('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)');
        $this->loseTheConnection();

        // Not a residual: the committed marker is what makes this crash decidable (a runaway COMMIT).
        $this->assertSame(['up/in_transaction/atomic'], $this->attempts());
        $this->assertTrue($this->tableExists('rz_demo_b'));
    }

    /**
     * Probe of the proof the proposal specifies for the failure handler (§4.2): ROLLBACK TO the witness savepoint,
     * then compare txid_current() with T0. NOT a test of the manager. The expectations are what PostgreSQL does.
     *
     * @param array<string, mixed> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('witnessCases')]
    public function testMechanismTheSavepointWitnessProvesOnlyAnIntactBoundaryAfterAFailedStatement(string $case, array $expected): void
    {
        $this->assertSame($expected, $this->probeFailureWitness($case, self::FILE));
    }

    /**
     * KNOWN RESIDUAL R1, NOT FIXED, pinned as the CAUSE of finding N1: after a failed statement the transaction is
     * aborted, so the txid witness is unreadable (25P02), and PDO::inTransaction() is true for the original
     * transaction and for a reopened one. An ordinary failure (A) and an unseen rollback with a committed write and a
     * reopened transaction (B) therefore look identical to a handler that has only those two, and leave the same
     * record, while B's write is committed. A handler that removed its record on that evidence would let the next run
     * re-run the file over committed work. This is why the proposal does not rely on them.
     */
    public function testKnownResidualR1DAFailedStatementHidesTheTxidSoAnUnseenRollbackLooksLikeAnOrdinaryFailure(): void
    {
        $ordinary = $this->probeFailureWitness('ordinary-failure', self::FILE);
        $this->reopenSession();
        $unseen = $this->probeFailureWitness('raw-rollback-write-begin-failure', self::FILE . '_unseen');

        foreach (['inTransaction', 'txidDirect', 'phase'] as $key) {
            $this->assertSame($ordinary[$key], $unseen[$key], "KNOWN RESIDUAL R1, NOT FIXED: '{$key}' cannot tell the ordinary failure from the unseen rollback");
        }
        $this->assertFalse($ordinary['b'], 'the ordinary failure committed nothing');
        $this->assertTrue($unseen['b'], 'KNOWN RESIDUAL R1, NOT FIXED: the unseen rollback left a committed write the record does not show');
    }

    /**
     * L17 of the third review: a file that leaves a transaction PREPARED keeps the record row locked, so the
     * handler's manual_review write waits. A lock timeout turns the wait into a failure that leaves `started`.
     * Skipped on a server with max_prepared_transactions = 0 (the default).
     */
    public function testMechanismAPreparedTransactionHoldsTheRecordRowSoTheManualReviewWriteNeedsALockTimeout(): void
    {
        if ((int) $this->pdo->query('SHOW max_prepared_transactions')->fetchColumn() < 1) {
            $this->markTestSkipped('max_prepared_transactions is 0 on this server');
        }
        $gid = 'rzg1_' . \bin2hex(\random_bytes(8));
        $this->startHandDrivenAttempt();
        $this->pdo->exec("PREPARE TRANSACTION '{$gid}'");
        $this->assertFalse($this->pdo->inTransaction());

        $state = 'no error';

        try {
            // Opened inside the try: if this connection fails, ROLLBACK PREPARED still runs and the database can be dropped.
            $handler = $this->postgres($this->isolated);
            $handler->getDBAdapter()->exec("SET lock_timeout = '300ms'");
            $stmt = $handler->getDBAdapter()->prepare("UPDATE razy_migration_attempts SET phase = 'manual_review' WHERE scope = ? AND migration = ?");
            $stmt->execute([self::SCOPE, self::FILE]);
        } catch (PDOException $e) {
            $state = (string) $e->getCode();
        } finally {
            $this->pdo->exec("ROLLBACK PREPARED '{$gid}'");
        }

        $this->assertSame('55P03', $state, 'without a lock timeout the write would wait for the prepared transaction; with one it fails and the record stays started');
        $this->assertSame(['up/started/atomic'], $this->attempts());
    }

    /**
     * Residual of the third review: a file can drop the session-level runner lock itself, and a rollback does not
     * bring it back. The handler's "this round still holds the lock" condition then fails, so the record is kept.
     */
    public function testMechanismAFileCanDropTheRunnerLockWithAdvisoryUnlockAllAndARollbackDoesNotRestoreIt(): void
    {
        [$k1, $k2] = MigrationLock::postgresKeyPair('razy_migrations', self::SCOPE);
        $pid = (int) $this->pdo->query('SELECT pg_backend_pid()')->fetchColumn();
        $held = $this->pdo->prepare("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = ?");
        $this->pdo->exec("SELECT pg_advisory_lock({$k1}, {$k2})");
        $held->execute([$pid]);
        $this->assertSame(1, (int) $held->fetchColumn(), 'the runner lock is held');

        $this->pdo->beginTransaction();
        $this->pdo->exec('SELECT pg_advisory_unlock_all()');
        $this->pdo->rollBack();

        $held->execute([$pid]);
        $this->assertSame(0, (int) $held->fetchColumn(), 'RESIDUAL: the lock is gone and the rollback did not restore it');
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
        $this->assertSame(['up/manual_review/atomic'], $this->attempts(), 'CONTRACT: the record flips to manual review');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'the reopened transaction is rolled back');
        $this->assertFalse($this->pdo->inTransaction(), 'and nothing is left open');
    }

    #[Group('rz-g1-contract')]
    public function testContractALostConnectionDuringAnAtomicFileIsManualReviewAndIsNeverRerunAutomatically(): void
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
        // Maintainer ruling on R1: every leftover `started` is manual review once the lock is gone. The manager cannot
        // infer what was committed, so even this ordinary crash (nothing committed) is not re-run by itself.
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: a leftover started record is manual review, never plain pending');
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh)->getMessage(), 'CONTRACT: the next run is refused, not applied');
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: a refused run never clears the record');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: and never re-runs the file');
        $this->assertSame(0, $this->ledgerRows());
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
    public function testContractALostConnectionDuringDownIsManualReviewAndTheRowIsKept(): void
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
        $this->assertSame(['down/started/atomic'], $this->attempts(), 'CONTRACT: the down record survived the crash');
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: a leftover started record is manual review for down too, not plain applied');
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh, 'rollback')->getMessage(), 'CONTRACT: the next rollback is refused');
        $this->assertSame(['down/started/atomic'], $this->attempts(), 'CONTRACT: a refused rollback never clears the record');
        $this->assertTrue($this->tableExists('rz_demo_a'), 'CONTRACT: and never re-runs down()');
        $this->assertSame(1, $this->ledgerRows());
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
        $this->assertSame(['down/started/direct'], $this->attempts(), 'CONTRACT: the record existed before the first down statement ran');
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh, 'rollback')->getMessage());
    }

    #[Group('rz-g1-contract')]
    public function testContractAConnectionLostDuringCommitWithNoLedgerRowIsManualReview(): void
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
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: the record survived; no ledger row says the COMMIT did not happen');
        $this->pdo->exec('DROP TRIGGER rz_demo_die ON razy_migrations');
        // The run that lost its link is gone. The manager does not take "no ledger row" as proof that nothing else
        // was committed: it is manual review, not an automatic re-run.
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: leftover started is manual review');
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh)->getMessage(), 'CONTRACT: refused, not re-run');
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: and the record is not cleared');
        $this->assertSame(0, $this->ledgerRows());
    }

    // §4.1 of the proposal (PROPOSED refusal, not built): the public Database::commit() / rollback() without a
    // matching beginTransaction() ends the manager's transaction through documented API.

    #[Group('rz-g1-contract')]
    public function testContractProposedAnUnbalancedPublicCommitIsRefusedBeforeItEndsTheFileTransaction(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . "\$schema->getDatabase()->commit();\n",
        ));

        $e = $this->expectAnyFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT (proposed refusal, §4.1): the unbalanced commit() was refused, so the file rolled back');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame([], $this->attempts(), 'CONTRACT (proposed refusal): a definite rollback leaves no record');
        $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsStringIgnoringCase('commit', $e->getMessage(), 'CONTRACT (proposed refusal): the refusal names the call');
    }

    #[Group('rz-g1-contract')]
    public function testContractProposedAnUnbalancedPublicRollbackIsRefusedBeforeItEndsTheFileTransaction(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$schema->getDatabase()->rollback();\n"
            . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)'),
        ));

        $e = $this->expectAnyFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_b'), 'CONTRACT (proposed refusal, §4.1): the write after the rollback() never ran');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT (proposed refusal): the file rolled back as a whole');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertSame([], $this->attempts(), 'CONTRACT (proposed refusal): a definite rollback leaves no record');
        $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsStringIgnoringCase('rollback', $e->getMessage(), 'CONTRACT (proposed refusal): the refusal names the call');
    }

    // R1, the detectable half and the lost-connection half (R1 stays open: see the mechanism tests above).

    #[Group('rz-g1-contract')]
    public function testContractARawRollbackThenAWriteIsDetectedWhileTheConnectionLives(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$schema->getDatabase()->getDBAdapter()->exec('ROLLBACK');\n"
            . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)'),
        );
        $manager = $this->manager($dir);

        $this->expectFailure($manager);

        $this->assertSame(0, $this->ledgerRows(), 'CONTRACT: never recorded as applied');
        $this->assertSame(['up/manual_review/atomic'], $this->attempts(), 'CONTRACT: the witness saw PDO::inTransaction() false and flipped the record');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'the CREATE before the ROLLBACK was rolled back');
        $this->assertTrue($this->tableExists('rz_demo_b'), 'residual: the write after the ROLLBACK is committed; it cannot be promised undone');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsString('manual review', $this->expectFailure($this->manager($dir))->getMessage(), 'CONTRACT: automatic re-run is blocked');
    }

    #[Group('rz-g1-contract')]
    public function testContractARawRollbackThenAWriteThenALostConnectionIsBlockedForManualReviewNotRerun(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$schema->getDatabase()->getDBAdapter()->exec('ROLLBACK');\n"
            . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)')
            . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir));
        $fresh = $this->reconnect($dir);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the CREATE before the ROLLBACK was rolled back');
        $this->assertTrue($this->tableExists('rz_demo_b'), 'the write after the ROLLBACK is committed');
        $this->assertSame(0, $this->ledgerRows());
        // R1 stays OPEN: this record is what an ordinary crash leaves too (testKnownResidualR1C). What the rule
        // buys is that the next run does not re-run the file on top of the committed write.
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: the marker rolled back, the record reads started');
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: a leftover started record is manual review');
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh)->getMessage(), 'CONTRACT: refused, not re-run over the committed write');
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: and not cleared');
        $this->assertTrue($this->tableExists('rz_demo_b'));
    }

    // §4.4 / §4.5, the other direction: down() with a runaway COMMIT (the ledger row still exists in both cases).

    #[Group('rz-g1-contract')]
    public function testContractADirectPdoCommitDuringDownIsDetectedAndBlocksTheFileForManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a') . "\$schema->getDatabase()->getDBAdapter()->exec('COMMIT');\n",
        );
        $manager = $this->manager($dir);
        $this->assertSame([self::FILE], $manager->migrate());

        $this->expectFailure($manager, 'rollback');

        $this->assertSame(1, $this->ledgerRows(), 'CONTRACT: the row is not removed after a runaway COMMIT');
        $this->assertSame(['down/manual_review/atomic'], $this->attempts(), 'CONTRACT: the down record flips to manual review');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'residual: the DROP before the COMMIT is committed while the row still says applied');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null);
        $this->assertStringContainsString('manual review', $this->expectFailure($this->manager($dir), 'rollback')->getMessage(), 'CONTRACT: automatic re-run is blocked');
    }

    #[Group('rz-g1-contract')]
    public function testContractALostConnectionAfterARunawayCommitDuringDownBlocksEvenThoughTheLedgerRowExists(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'),
            $this->raw('DROP TABLE rz_demo_a')
            . "\$schema->getDatabase()->getDBAdapter()->exec('COMMIT');\n"
            . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->assertSame([self::FILE], $this->manager($dir)->migrate());
        $this->armKiller();

        $this->expectAnyFailure($this->manager($dir), 'rollback');
        $fresh = $this->reconnect($dir);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'committed by the runaway COMMIT');
        $this->assertSame(1, $this->ledgerRows(), 'the ledger row still exists: a block rule that needs "no ledger row" would let this through');
        $this->assertSame(['down/in_transaction/atomic'], $this->attempts(), 'CONTRACT: the in-transaction marker committed with the down work');
        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: any committed in_transaction record blocks, up or down');
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh, 'rollback')->getMessage(), 'CONTRACT: rollback() is refused');
    }

    // N1 of the second review: the failure handler cannot read txid_current() after a failed statement. The pair below
    // separates the ordinary failure (the run may remove its own record: provably definite) from a boundary the
    // manager did not see (the record is kept, manual review, never a plain pending file).

    #[Group('rz-g1-contract')]
    public function testContractAnOrdinaryFailingStatementLeavesNoRecordAndAPlainPendingFile(): void
    {
        $this->requireContract();
        $manager = $this->manager($this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        ));

        $this->expectFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the file rolled back as a whole');
        $this->assertSame([], $this->attempts(), 'CONTRACT: a provably definite rollback (savepoint proof) removes the run\'s own record');
        $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: plain pending');
    }

    #[Group('rz-g1-contract')]
    public function testContractAnUnseenRollbackAReopenedTransactionAndAFailingStatementKeepTheRecordForManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$pdo = \$schema->getDatabase()->getDBAdapter();\n"
            . "\$pdo->exec('ROLLBACK');\n"
            . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)')
            . "\$pdo->exec('BEGIN');\n"
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        );
        $manager = $this->manager($dir);

        $this->expectFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the CREATE before the ROLLBACK was rolled back');
        $this->assertTrue($this->tableExists('rz_demo_b'), 'the write after the ROLLBACK is committed');
        $kept = $this->attempts();
        $this->assertContains($kept, [['up/started/atomic'], ['up/manual_review/atomic']], 'CONTRACT: the record is kept, never self-removed, because the rollback cannot be proven definite');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: manual review, not a plain pending file');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertStringContainsString('manual review', $this->expectFailure($this->manager($dir))->getMessage(), 'CONTRACT: the next run is refused over the committed write');
    }

    #[Group('rz-g1-contract')]
    public function testContractARawCommitAReopenedTransactionAndAFailingStatementKeepTheRecordForManualReview(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$pdo = \$schema->getDatabase()->getDBAdapter();\n"
            . "\$pdo->exec('COMMIT');\n"
            . "\$pdo->exec('BEGIN');\n"
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        );
        $manager = $this->manager($dir);

        $this->expectFailure($manager);

        $this->assertTrue($this->tableExists('rz_demo_a'), 'committed by the runaway COMMIT');
        $this->assertContains($this->attempts(), [['up/in_transaction/atomic'], ['up/manual_review/atomic']], 'CONTRACT: the handler reads the committed marker and deletes nothing');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null);
        $this->assertSame(0, $this->ledgerRows());
        $this->assertStringContainsString('manual review', $this->expectFailure($this->manager($dir))->getMessage(), 'CONTRACT: the next run is refused');
    }

    /**
     * Through public API only (rollback(), beginTransaction()). The assertion holds with or without the proposed
     * refusal of §4.1: with it the unbalanced rollback() never runs and the file rolls back as a whole; without it
     * the committed write must not be left under a plain pending file.
     */
    #[Group('rz-g1-contract')]
    public function testContractAnUnbalancedPublicRollbackAReopenedTransactionAndAFailingStatementNeverLeaveACommittedWriteUnderAPlainPendingFile(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "\$db = \$schema->getDatabase();\n"
            . "\$db->rollback();\n"
            . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)')
            . "\$db->beginTransaction();\n"
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        );
        $manager = $this->manager($dir);

        $this->expectAnyFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the file never leaves its first statement committed');
        if ($this->tableExists('rz_demo_b')) {
            $this->assertNotSame([], $this->attempts(), 'CONTRACT: a committed write after an unseen rollback keeps the record');
            $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: and the file is manual review');
        } else {
            $this->assertSame('pending', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: refused beforehand, so a plain pending file');
        }
        $this->assertSame(0, $this->ledgerRows());
    }

    /**
     * N2/N3 (proposed refusal 2 of §5, not built): the manager decides from the ACTUAL PDO driver. A base-Driver class
     * whose connect() opens a real pgsql PDO reports no transactional DDL, and is reachable both by replacing the
     * built-in name and by a custom alias, so registration-time checks cannot close the route. The manager must
     * refuse before it runs any file. The registry is process-wide: the built-in name is restored in `finally`.
     */
    #[Group('rz-g1-contract')]
    #[\PHPUnit\Framework\Attributes\DataProvider('driverNames')]
    public function testContractProposedTheManagerRefusesBeforeAnyFileWhenThePdoDriverIsPgsqlButTheCapabilityIsNot(string $name): void
    {
        $this->requireContract();
        $s = $this->settings();
        // A base-Driver class (so no PostgreSQL subclass, and its capability flag is the base default) that opens a real
        // pgsql PDO by delegating to the built-in driver for everything else, so that today's code runs files on it.
        $stub = new class() extends Driver {
            private PostgreSQL $inner;

            public function getType(): string
            {
                // The migration lock resolves its SQL by this type, so a driver that wants to run files reports pgsql.
                return 'pgsql';
            }

            public function connect(array $config): bool
            {
                $this->inner = new PostgreSQL();
                $this->lastConnectConfig = $config;
                $this->connected = $this->inner->connect($config);
                $this->adapter = $this->inner->getAdapter();

                return $this->connected;
            }

            public function getConnectionOptions(): array
            {
                return $this->inner->getConnectionOptions();
            }

            public function tableExists(string $tableName): bool
            {
                return $this->inner->tableExists($tableName);
            }

            public function getCharset(): array
            {
                return $this->inner->getCharset();
            }

            public function getCollation(string $charset): array
            {
                return $this->inner->getCollation($charset);
            }

            public function setTimezone(string $timezone): void
            {
                $this->inner->setTimezone($timezone);
            }

            public function getLimitSyntax(int $position, int $length): string
            {
                return $this->inner->getLimitSyntax($position, $length);
            }

            public function getAutoIncrementSyntax(int $length): string
            {
                return $this->inner->getAutoIncrementSyntax($length);
            }

            public function getUpsertSyntax(string $tableName, array $columns, array $duplicateKeys, callable $valueGetter): string
            {
                return $this->inner->getUpsertSyntax($tableName, $columns, $duplicateKeys, $valueGetter);
            }

            public function getConcatSyntax(array $parts): string
            {
                return $this->inner->getConcatSyntax($parts);
            }

            public function quoteIdentifier(string $identifier): string
            {
                return $this->inner->quoteIdentifier($identifier);
            }
        };
        $dir = $this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'));

        $outcome = 'ran';

        try {
            Database::registerDriver($name, $stub::class);
            $db = new Database('rz_demo_stub_' . \bin2hex(\random_bytes(4)));
            if (!$db->connectWithDriver($name, [
                'host' => $s['host'], 'port' => $s['port'], 'database' => $this->isolated,
                'username' => $s['username'], 'password' => $s['password'],
            ])) {
                $this->fail('could not connect the stub driver (connection details are never printed)');
            }
            $this->assertSame('pgsql', $db->getDBAdapter()->getAttribute(PDO::ATTR_DRIVER_NAME));
            $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
            $manager->addPath($dir);

            try {
                $manager->migrate();
            } catch (Throwable) {
                $outcome = 'refused';
            }
        } finally {
            $this->forgetStubDriver($name);
        }

        $this->assertSame('refused', $outcome, 'CONTRACT (proposed, §5): migrate() refuses on a real pgsql PDO whose driver reports no transactional DDL');
        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: refused before any file ran, never degraded to non-atomic');
    }

    // Ruling: the pre-refusal of §4.1 must keep legal nested savepoints working.

    #[Group('rz-g1-contract')]
    public function testContractProposedTheRefusalKeepsLegalNestedSavepointsAndACaughtFailureWorking(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            '$db = $schema->getDatabase();' . "\n"
            . '$db->transaction(function () use ($schema): void {' . "\n"
            . $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . "});\n"
            . 'try {' . "\n"
            . '    $db->transaction(function () use ($schema): void {' . "\n"
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)')
            . "    });\n"
            . '} catch (\Throwable) {' . "\n"
            . "}\n"
            . '$db->beginTransaction();' . "\n"
            . $this->raw('CREATE TABLE rz_demo_b (id integer PRIMARY KEY)')
            . '$db->commit();' . "\n",
        );
        $manager = $this->manager($dir);

        $this->assertSame([self::FILE], $manager->migrate(), 'balanced and nested savepoint calls are not refused');

        $this->assertTrue($this->tableExists('rz_demo_a'));
        $this->assertTrue($this->tableExists('rz_demo_b'));
        $this->assertSame(1, $this->ledgerRows());
        $this->assertSame([], $this->attempts(), 'CONTRACT: the file ran as one unit and its record went with the ledger row');
        $this->assertSame('applied', $manager->getStatus()[0]['state'] ?? null);
    }

    // Ruling: a run removes its own record only when the record matches this round EXACTLY (its run token).

    /**
     * Condition 6 of the proposal's six (§4.2): the record must match this round exactly. A file cannot stage this from
     * inside its own transaction: an UPDATE of the record there is undone by the final ROLLBACK (which would make a
     * matching record), and a peer session cannot change it while the manager's transaction holds the row (55P03). So
     * the other round's token has to be COMMITTED BEFORE step 2. A BEFORE INSERT trigger on the intent table does that:
     * step 1 (autocommit) then stores another token than the one this round remembers, the file fails ordinarily, all
     * of conditions 1 to 5 hold, and only the conditional DELETE (run_id = this round's token) finds 0 rows.
     *
     * The trigger needs the intent table before migrate(), so this test depends on ensureTrackingTable() creating it
     * (the proposal's implementation does). Today the table does not exist, so the test fails at that precondition with
     * a CONTRACT message, and the token behaviour itself is only exercised once the implementation exists.
     */
    #[Group('rz-g1-contract')]
    public function testContractARecordThatDoesNotMatchThisRoundExactlyIsNeverSelfRemoved(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)')
            . $this->raw('INSERT INTO rz_demo_missing (id) VALUES (1)'),
        );
        $manager = $this->manager($dir);
        $manager->ensureTrackingTable();
        $this->assertTrue($this->tableExists(self::ATTEMPTS), 'CONTRACT: ensureTrackingTable() creates the intent table, so a trigger can be put on it before migrate()');
        $this->pdo->exec(
            'CREATE FUNCTION rz_demo_other_round() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN NEW.run_id := \'another-round\'; RETURN NEW; END $$',
        );
        $this->pdo->exec('CREATE TRIGGER rz_demo_other_round BEFORE INSERT ON razy_migration_attempts FOR EACH ROW EXECUTE FUNCTION rz_demo_other_round()');

        $this->expectAnyFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the savepoint proof held, so the file rolled back as a whole');
        $this->assertNotSame([], $this->attempts(), 'CONTRACT: the record carries another token, it does not match this round exactly, so it is kept');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null);
        $this->assertSame(0, $this->ledgerRows());
        $this->assertStringContainsString('manual review', $this->expectFailure($this->manager($dir))->getMessage(), 'CONTRACT: the next run is refused');
    }

    // L15: a COMMIT the server refused leaves no open transaction, so the proof cannot hold: manual review, not pending.

    #[Group('rz-g1-contract')]
    public function testContractACommitTheServerRefusedIsManualReviewBecauseTheProofCannotHold(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir($this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)'));
        $manager = $this->manager($dir);
        $manager->ensureTrackingTable();
        $this->pdo->exec(
            'CREATE FUNCTION rz_demo_refuse_commit() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION \'rz_demo_refuse\'; END $$',
        );
        $this->pdo->exec('CREATE CONSTRAINT TRIGGER rz_demo_refuse_commit AFTER INSERT ON razy_migrations DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION rz_demo_refuse_commit()');

        $this->expectAnyFailure($manager);

        $this->assertFalse($this->tableExists('rz_demo_a'), 'CONTRACT: the server rolled the transaction back when it refused the COMMIT');
        $this->assertSame(0, $this->ledgerRows());
        $this->assertNotSame([], $this->attempts(), 'CONTRACT: no transaction is open after the refusal, the proof cannot hold, the record is kept');
        $this->assertSame('manual_review', $manager->getStatus()[0]['state'] ?? null, 'CONTRACT: manual review, not plain pending (a deliberate false positive)');
    }

    // §6 of the proposal: status is read-only; every state transition takes the runner lock.
    // RZ-G1 PR 1 made this case pass, so it left the rz-g1-contract group and runs in the normal suite. Its name and
    // its five assertions are unchanged.

    public function testContractStatusNeverModifiesTheDatabase(): void
    {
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
    public function testContractALeftoverRecordIsNeverClearedAutomaticallyAndReadsRunningOnlyWhileTheLockIsHeld(): void
    {
        $this->requireContract();
        $dir = $this->migrationDir(
            $this->raw('CREATE TABLE rz_demo_a (id integer PRIMARY KEY)') . $this->killBackend() . $this->raw('SELECT 1'),
        );
        $this->armKiller();
        $this->expectAnyFailure($this->manager($dir));
        $fresh = $this->reconnect($dir);
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: the record written before the work survived the crash');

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

        $this->assertSame('manual_review', $fresh->getStatus()[0]['state'] ?? null, 'CONTRACT: with the lock free the same record is manual review');
        $this->assertStringContainsString('manual review', $this->expectFailure($fresh)->getMessage(), 'CONTRACT: and the run is refused');
        $this->assertSame(['up/started/atomic'], $this->attempts(), 'CONTRACT: no run, status call or lock release ever clears it');
        $this->assertFalse($this->tableExists('rz_demo_a'));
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
        // DROP DATABASE ... WITH (FORCE) needs PostgreSQL 13 or later.
        if ((int) $pdo->query('SHOW server_version_num')->fetchColumn() < 130000) {
            $this->markTestSkipped('PostgreSQL 13 or later is required (DROP DATABASE ... WITH (FORCE))');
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

    /**
     * Drive §4.2 steps 1 and 2 of the proposal by hand, with Razy's public Database API, on the isolated database:
     * the intent table (created here; Razy has none), the record committed in autocommit as 'started', then the
     * manager's transaction at level 1 and the marker UPDATE to 'in_transaction' as its first statement.
     */
    private function startHandDrivenAttempt(string $migration = self::FILE): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS razy_migration_attempts (scope text NOT NULL, migration text NOT NULL, direction text NOT NULL, '
            . 'phase text NOT NULL, atomic boolean NOT NULL, PRIMARY KEY (scope, migration, direction))',
        );
        $insert = $this->pdo->prepare("INSERT INTO razy_migration_attempts VALUES (?, ?, 'up', 'started', true)");
        $insert->execute([self::SCOPE, $migration]);

        $this->db->beginTransaction();
        $marker = $this->pdo->prepare("UPDATE razy_migration_attempts SET phase = 'in_transaction' WHERE scope = ? AND migration = ?");
        $marker->execute([self::SCOPE, $migration]);
    }

    /**
     * §4.2 step 2 of the proposal, the witness part: read T0 inside the manager's transaction and set the witness
     * savepoint. Returns T0.
     */
    private function armWitness(): string
    {
        $t0 = (string) $this->pdo->query('SELECT txid_current()')->fetchColumn();
        $this->pdo->exec('SAVEPOINT ' . self::WITNESS);

        return $t0;
    }

    /** A scalar read that reports an error as its SQLSTATE instead of throwing: "!25P02". */
    private function scalarOrState(string $sql): string
    {
        try {
            return (string) $this->pdo->query($sql)->fetchColumn();
        } catch (PDOException $e) {
            return '!' . $e->getCode();
        }
    }

    /**
     * Probe what a failure handler can read, and whether the proposed proof holds, after the file did `$case`.
     * The case runs on the session under test, after steps 1-2 and the witness savepoint, then a statement fails
     * (or, for `php-exception`, only a PHP exception is raised). Nothing here is the manager.
     *
     * @return array{inTransaction: bool, txidDirect: string, rollbackTo: string, intact: bool, phase: string, b: bool}
     */
    private function probeFailureWitness(string $case, string $migration): array
    {
        $this->startHandDrivenAttempt($migration);
        $t0 = $this->armWitness();
        $fail = static function (PDO $pdo): void {
            try {
                $pdo->exec('INSERT INTO rz_demo_missing (id) VALUES (1)');
            } catch (PDOException) {
                // expected: the statement fails and PostgreSQL aborts the transaction
            }
        };
        $makeB = fn () => $this->pdo->exec('CREATE TABLE IF NOT EXISTS rz_demo_b (id integer PRIMARY KEY)');

        match ($case) {
            'ordinary-failure' => $fail($this->pdo),
            'php-exception' => null,
            'raw-rollback-write-begin-failure' => [$this->pdo->exec('ROLLBACK'), $makeB(), $this->pdo->exec('BEGIN'), $fail($this->pdo)],
            'public-rollback-write-begin-failure' => [$this->db->rollback(), $makeB(), $this->db->beginTransaction(), $fail($this->pdo)],
            'raw-commit-begin-failure' => [$this->pdo->exec('COMMIT'), $this->pdo->exec('BEGIN'), $fail($this->pdo)],
            'raw-rollback-write-failure' => [$this->pdo->exec('ROLLBACK'), $makeB(), $fail($this->pdo)],
            'raw-rollback-begin-same-savepoint-failure' => [
                $this->pdo->exec('ROLLBACK'), $makeB(), $this->pdo->exec('BEGIN'), $this->pdo->exec('SAVEPOINT ' . self::WITNESS), $fail($this->pdo),
            ],
            'file-releases-the-witness-failure' => [$this->pdo->exec('RELEASE SAVEPOINT ' . self::WITNESS), $fail($this->pdo)],
        };

        // What the failure handler sees first: PDO's flag and the txid, which PostgreSQL refuses in an aborted transaction.
        $inTransaction = $this->pdo->inTransaction();
        $txidDirect = $this->scalarOrState('SELECT txid_current()');
        // The proof of the proposal: ROLLBACK TO the witness savepoint, then read the txid and compare it with T0.
        $rollbackTo = 'ok';
        try {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::WITNESS);
        } catch (PDOException $e) {
            $rollbackTo = (string) $e->getCode();
        }
        $intact = $rollbackTo === 'ok' && $this->scalarOrState('SELECT txid_current()') === $t0;

        // What an unconditional "boundary intact" handler would do next, to show the record it would leave.
        if ($this->pdo->inTransaction()) {
            $this->pdo->exec('ROLLBACK');
        }
        $phase = $this->pdo->prepare('SELECT phase FROM razy_migration_attempts WHERE scope = ? AND migration = ?');
        $phase->execute([self::SCOPE, $migration]);

        return [
            'inTransaction' => $inTransaction,
            'txidDirect' => $txidDirect === $t0 ? 'T0' : (\ctype_digit($txidDirect) ? 'other-txid' : $txidDirect),
            'rollbackTo' => $rollbackTo,
            'intact' => $intact,
            'phase' => (string) $phase->fetchColumn(),
            'b' => $this->tableExists('rz_demo_b'),
        ];
    }

    /** End the session under test from a peer session (a crash or a lost connection), then reopen on the same database. */
    private function loseTheConnection(): void
    {
        $peer = $this->postgres($this->isolated);
        $pid = (int) $this->pdo->query('SELECT pg_backend_pid()')->fetchColumn();
        $peer->getDBAdapter()->exec('SELECT pg_terminate_backend(' . $pid . ')');
        \usleep(300_000);
        $this->reopenSession();
    }

    private function reopenSession(): void
    {
        unset($this->pdo, $this->db);
        $this->db = $this->postgres($this->isolated);
        $this->pdo = $this->db->getDBAdapter();
    }

    /** Replace the (possibly killed) session with a new one on the same isolated database and return a manager on it. */
    private function reconnect(string $dir): MigrationManager
    {
        $this->reopenSession();
        $GLOBALS['__razy_atomic_kill'] = false;

        return $this->manager($dir);
    }

    /**
     * Undo registerDriver() for the stub. Database has no unregister API, so a custom alias is removed from the static
     * registry by reflection (a test of the framework itself, never application code), and the built-in name is put
     * back to the real class. Without this the alias would stay registered to the stub for the rest of the process.
     */
    private function forgetStubDriver(string $name): void
    {
        if (\strtolower($name) === 'pgsql') {
            Database::registerDriver('pgsql', PostgreSQL::class);

            return;
        }
        $registry = new ReflectionProperty(Database::class, 'driverRegistry');
        $drivers = $registry->getValue();
        unset($drivers[\strtolower($name)]);
        $registry->setValue(null, $drivers);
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
