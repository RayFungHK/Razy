<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Razy\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\Driver\MySQL;
use Razy\Database\Driver\PostgreSQL;
use Razy\Database\Driver\SQLite;
use Razy\Database\Statement;
use Razy\Exception\InvalidOperandException;
use Razy\Exception\QueryException;
use Razy\Exception\TransactionException;
use Razy\Tests\Fixtures\LosableDriver;
use WeakReference;

require_once __DIR__ . '/fixtures/database/LosableDriver.php';

/**
 * The dropped-persistent-link recovery contract (live-caught by the benchmark
 * worker's "MySQL server has gone away", 2026-09 — a worker outlives the idle
 * link, the pool hands back the dead handle, and nothing used to recover).
 *
 * The full path is proven by fault-injection against real MySQL (KILL the link,
 * next query must recover on a fresh one); CI's matrix has no MySQL, so the
 * wiring is pinned here at source — positive form, per house convention.
 *
 * RZ-DB-RETRY: when a statement may run again on a new link, with the MySQL
 * driver's rules on a link that fails on demand (fixtures/database).
 *
 * RZ-DB-SESSION: the server session behind each link. These run against a real
 * Postgres when RAZY_TEST_PGSQL_HOST is set (CI's postgres-integration job; a
 * skip there is a failure).
 */
final class DatabaseReconnectTest extends TestCase
{
    /**
     * The two supported ways for components to work in one transaction.
     *
     * @return array<string, array{string, bool}>
     */
    public static function sharedSessionProvider(): array
    {
        return [
            'the same registered name' => ['rz_session_caller', false],
            'another name, both persistent' => ['rz_session_component', true],
        ];
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function persistentProvider(): array
    {
        return [
            'true opts in' => [true, true],
            'false' => [false, false],
            'the string false is not an opt-in' => ['false', false],
            'only the boolean opts in' => [1, false],
        ];
    }

    /**
     * Every way a Statement is built, on the table t (id int, n text).
     *
     * @return array<string, array{callable(Database): mixed}>
     */
    public static function statementProvider(): array
    {
        return [
            'raw' => [static fn (Database $db) => $db->prepare('SELECT 1')->query()],
            'where' => [static fn (Database $db) => $db->prepare()->select('*')->from('t')->where('id=?|(id=1,n="x")')->lazyGroup(['id' => 1])],
            'join' => [static fn (Database $db) => $db->prepare()->select('a.id')->from('a.t-b.t[?a.id=b.id]')->where('a.id=1')->lazy()],
            'sub-query' => [static function (Database $db): void {
                $statement = $db->prepare()->select('x.id')->from('x.t');
                $statement->alias('x')->select('*')->from('t')->where('id=1');
                $statement->query();
            }],
            'order expression' => [static fn (Database $db) => $db->prepare()->select('id')->from('t')->order('>id=1')->lazy()],
            'insert' => [static fn (Database $db) => $db->insert('t', ['id'])->query(['id' => 5])],
            'update' => [static fn (Database $db) => $db->update('t', ['n="a"&("b"&"c")', 'id++'])->where('id=5')->query()],
            'delete' => [static fn (Database $db) => $db->delete('t', ['id' => [5, 6]])->query()],
            'transaction' => [static fn (Database $db) => $db->transaction(static fn (Database $inner) => $inner->prepare('SELECT 1')->query())],
            'refused where' => [static function (Database $db): void {
                try {
                    $db->prepare()->select('*')->from('t')->where('id=evil()')->query();
                    self::fail('the operand must be refused');
                } catch (InvalidOperandException) {
                }
            }],
            'refused update' => [static function (Database $db): void {
                try {
                    $db->update('t', ['n=evil()'])->query();
                    self::fail('the operand must be refused');
                } catch (InvalidOperandException) {
                }
            }],
            'builder plugin' => [static function (Database $db): void {
                Statement::addPluginFolder(\dirname(__DIR__) . '/src/plugins/Statement');
                $builder = $db->prepare()->select('x.id')->from('x.t');
                $builder->alias('x')->builder('Max', 'n', 'id');
                self::assertStringContainsString('LEFT JOIN', $builder->getSyntax());
            }],
        ];
    }

    /**
     * @return array<string, array{array{string, int|null, string|null}|null, bool}>
     */
    public static function mysqlErrorProvider(): array
    {
        return [
            'server has gone away' => [['HY000', 2006, 'MySQL server has gone away'], true],
            'lost during the query' => [['HY000', 2013, 'Lost connection to server during query'], true],
            'a duplicate key with the value 2013' => [['23000', 1062, "Duplicate entry '2013' for key 'PRIMARY'"], false],
            'text that reads like a loss' => [['22007', 1292, "Incorrect value: 'server has gone away 2006'"], false],
            'no driver code' => [null, false],
        ];
    }

    /**
     * @return array<string, array{callable(Database): mixed}>
     */
    public static function openTransactionProvider(): array
    {
        return [
            'Database::beginTransaction()' => [static fn (Database $db) => $db->beginTransaction()],
            'nested' => [static function (Database $db): void {
                $db->beginTransaction();
                $db->beginTransaction();
            }],
            "the PDO's own" => [static fn (Database $db) => $db->getDBAdapter()->beginTransaction()],
            "the PDO's own, after a rollback that failed on a live link" => [static function (Database $db): void {
                $db->beginTransaction();
                $db->getDBAdapter()->commit();

                try {
                    $db->rollback();
                    self::fail('there is nothing to roll back');
                } catch (TransactionException) {
                }
                $db->getDBAdapter()->beginTransaction();
            }],
        ];
    }

    public function testRecoveryRebuildsEverythingThatHoldsTheOldLink(): void
    {
        $source = (string) \str_replace("\r\n", "\n", (string) \file_get_contents(
            \dirname(__DIR__) . '/src/library/Razy/Database.php'
        ));

        // The recovery must resynchronize everything caching the OLD link:
        // adapter, pool, transaction — a purged-but-referenced stale object
        // reproduces the bug exactly (fault-injection proved it).
        $this->assertMatchesRegularExpression(
            '/private function recoverConnection.*?\$this->adapter = \$this->driver->getAdapter\(\);.*?new StatementPool\(\$this->adapter\).*?new Transaction\(\$this->adapter\).*?\}/s',
            $source,
            'recoverConnection must rebuild adapter reference, statement pool, and transaction off the fresh link'
        );
    }

    public function testMysqlDriverReconnectsNonPersistent(): void
    {
        $source = (string) \str_replace("\r\n", "\n", (string) \file_get_contents(
            \dirname(__DIR__) . '/src/library/Razy/Database/Driver/MySQL.php'
        ));

        // Forcing persistence OFF on the retry is the whole trick: asking the
        // pool for another persistent link may hand back another dead one.
        $this->assertMatchesRegularExpression(
            '/public function reconnect.*?PDO::ATTR_PERSISTENT\] = false.*?\}/s',
            $source,
            'MySQL reconnect must force a fresh non-persistent link (the pool may hold more dead ones)'
        );

        $this->assertStringContainsString(
            '$this->lastConnectConfig = $config;',
            $source,
            'connect() must record its config as fuel for reconnect()'
        );
    }

    /**
     * @param array{string, int|null, string|null}|null $errorInfo
     */
    #[DataProvider('mysqlErrorProvider')]
    public function testMysqlJudgesALossByTheErrorCode(?array $errorInfo, bool $lost): void
    {
        $e = new PDOException('SQLSTATE: 2006 2013 gone away Lost connection');
        $e->errorInfo = $errorInfo;

        $this->assertSame($lost, (new MySQL())->isConnectionLoss($e));
        $this->assertFalse((new PostgreSQL())->isConnectionLoss($e));
        $this->assertFalse((new SQLite())->isConnectionLoss($e));
    }

    public function testALostLinkOutsideATransactionIsRetriedOnce(): void
    {
        $this->onALosableLink(function (Database $db, LosableDriver $driver): void {
            $driver->lose();
            $db->prepare('INSERT INTO t VALUES (1)')->query();

            $this->assertSame(1, $driver->reconnects);
            $this->assertEquals([1], $this->ids($db, 't'));
        });
    }

    /**
     * @param callable(Database): mixed $begin
     */
    #[DataProvider('openTransactionProvider')]
    public function testALostLinkInsideATransactionIsNeverRetried(callable $begin): void
    {
        $this->onALosableLink(function (Database $db, LosableDriver $driver, PDO $watch) use ($begin): void {
            $begin($db);
            $db->prepare('INSERT INTO t VALUES (1)')->query();
            $driver->lose();

            foreach ([2, 3] as $id) {
                try {
                    $db->prepare("INSERT INTO t VALUES ({$id})")->query();
                    $this->fail('the write left its transaction');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('gone away', $e->getMessage());
                }
            }
            $this->assertSame(0, $driver->reconnects);
            $this->assertEquals([], $watch->query('SELECT id FROM t')->fetchAll());
        });
    }

    public function testTheInstanceRecoversOnceTheCallerEndedTheLostTransaction(): void
    {
        $this->onALosableLink(function (Database $db, LosableDriver $driver): void {
            $db->beginTransaction();
            $driver->lose();

            try {
                $db->rollback();
                $this->fail('the rollback cannot reach the server');
            } catch (TransactionException) {
            }
            $db->prepare('INSERT INTO t VALUES (4)')->query();

            $this->assertSame(1, $driver->reconnects);
            $this->assertEquals([4], $this->ids($db, 't'));
        });
    }

    public function testAnSqliteErrorThatNames2013KeepsTheDatabase(): void
    {
        $db = new Database();
        $this->assertTrue($db->connectWithDriver('sqlite', ['path' => ':memory:']));
        $link = $db->getDBAdapter();
        $link->exec('CREATE TABLE t_2013 (id int PRIMARY KEY)');

        $this->assertDuplicateKeyIsReported($db, 't_2013', 1);
        $this->assertSame($link, $db->getDBAdapter(), 'the instance moved to another database');
    }

    public function testAPostgresErrorThatNames2013KeepsTheLink(): void
    {
        $db = $this->pgsql();
        $table = 'rz_session_' . \bin2hex(\random_bytes(4));
        $db->getDBAdapter()->exec("CREATE TABLE {$table} (id int PRIMARY KEY)");

        try {
            $this->assertDuplicateKeyIsReported($db, $table, 2013);
            $this->assertTrue($db->getDriver()->isConnected(), 'the error was taken for a lost link');
        } finally {
            $db->getDBAdapter()->exec("DROP TABLE {$table}");
        }
    }

    public function testAPostgresLinkLostInsideATransactionIsReported(): void
    {
        $watch = $this->pgsql();
        $db = $this->pgsql();
        $table = 'rz_session_' . \bin2hex(\random_bytes(4));
        $watch->getDBAdapter()->exec("CREATE TABLE {$table} (id int)");

        try {
            $db->beginTransaction();
            $db->prepare("INSERT INTO {$table} VALUES (1)")->query();
            $this->scalar($watch, 'SELECT pg_terminate_backend(' . $this->scalar($db, 'SELECT pg_backend_pid()') . ', 5000)');

            foreach ([2, 3] as $id) {
                try {
                    @$db->prepare("INSERT INTO {$table} VALUES ({$id})")->query();
                    $this->fail('the write left its transaction');
                } catch (QueryException) {
                }
            }
            $this->assertSame([], $this->ids($watch, $table));
        } finally {
            $watch->getDBAdapter()->exec("DROP TABLE {$table}");
        }
    }

    public function testEveryDriverReconnectsToItsOwnDatabaseOrNotAtAll(): void
    {
        $path = (string) \tempnam(\sys_get_temp_dir(), 'razy-reconnect');

        try {
            $driver = new SQLite();
            $this->assertFalse($driver->reconnect(), 'nothing was connected before');
            $driver->connect(['path' => $path]);
            $driver->getAdapter()->exec('CREATE TABLE t (id int)');
            $this->assertTrue($driver->reconnect());
            $this->assertTrue($driver->tableExists('t'));
            unset($driver);
        } finally {
            \unlink($path);
        }
    }

    public function testOneInstanceCannotEndAnothersTransaction(): void
    {
        $owner = $this->pgsql();
        $other = $this->pgsql();
        $table = 'rz_session_' . \bin2hex(\random_bytes(4));
        $owner->getDBAdapter()->exec("CREATE TABLE {$table} (id int)");

        try {
            $owner->beginTransaction();
            $owner->getDBAdapter()->exec("INSERT INTO {$table} VALUES (1)");
            $other->getDBAdapter()->exec('ROLLBACK');
            $this->assertTrue($owner->getDBAdapter()->inTransaction(), 'the other instance ended this transaction');

            $other->beginTransaction();
            $other->getDBAdapter()->exec("INSERT INTO {$table} VALUES (2)");
            $owner->commit();
            $other->rollback();

            $this->assertEquals([1], $this->ids($owner, $table), 'each instance commits and rolls back only its own rows');
        } finally {
            $owner->getDBAdapter()->exec('ROLLBACK');
            $owner->getDBAdapter()->exec("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function testReleasingOneInstanceKeepsAnothersTransactionOpen(): void
    {
        $owner = $this->pgsql();
        $other = $this->pgsql();
        $owner->beginTransaction();
        unset($other);

        $this->assertTrue($owner->getDBAdapter()->inTransaction());
        $owner->rollback();
    }

    /**
     * On a shared session the connect's own SET fails inside the aborted
     * transaction, and freeing that PDO rolls it back: the caller's next write
     * would then commit on its own.
     */
    public function testConnectingDuringAnAbortedTransactionLeavesItAborted(): void
    {
        $caller = $this->pgsql();
        $pdo = $caller->getDBAdapter();
        $table = 'rz_session_' . \bin2hex(\random_bytes(4));
        $pdo->exec("CREATE TABLE {$table} (id int)");
        $write = static function (string $sql) use ($pdo): ?string {
            try {
                $pdo->exec($sql);

                return null;
            } catch (PDOException $e) {
                return (string) $e->getCode();
            }
        };

        try {
            $caller->beginTransaction();
            $this->assertSame('22012', $write('SELECT 1/0'));
            $this->pgsql();

            $this->assertSame('25P02', $write("INSERT INTO {$table} VALUES (1)"), 'the write must not leave the aborted transaction');
            $caller->rollback();
            $this->assertSame([], $this->ids($caller, $table));
        } finally {
            $pdo->exec('ROLLBACK');
            $pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function testSettingsAndAdvisoryLocksStayWithTheirInstance(): void
    {
        $owner = $this->pgsql();
        $other = $this->pgsql();
        $default = $this->scalar($other, 'SHOW TIME ZONE');
        $key = \random_int(1, 2147483647);

        $owner->setTimezone('Pacific/Chatham');
        $this->scalar($owner, "SELECT pg_advisory_lock({$key})");

        $this->assertSame($default, $this->scalar($other, 'SHOW TIME ZONE'));
        $this->assertFalse($this->scalar($other, "SELECT pg_try_advisory_lock({$key})"), 'a lock must exclude the other instance');
    }

    /**
     * Releasing and connecting again in one process is what the next request
     * of that process does: PDO keeps persistent links per process.
     */
    public function testNothingIsCarriedToTheNextConnection(): void
    {
        $first = $this->pgsql();
        $default = $this->scalar($first, 'SHOW TIME ZONE');
        $pid = $this->scalar($first, 'SELECT pg_backend_pid()');
        $first->setTimezone('Pacific/Chatham');
        $this->scalar($first, 'SELECT pg_advisory_lock(' . \random_int(1, 2147483647) . ')');
        unset($first);

        $next = $this->pgsql();
        $this->assertNotSame($pid, $this->scalar($next, 'SELECT pg_backend_pid()'));
        $this->assertSame($default, $this->scalar($next, 'SHOW TIME ZONE'));
        $locks = $this->scalar($next, "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()");
        $this->assertSame(0, (int) $locks, 'a session lock must end with its connection');
    }

    /**
     * Without the cycle collector: an object that only it can free keeps the
     * server session open long after the caller let go of the Database.
     *
     * @param callable(Database): mixed $work
     */
    #[DataProvider('statementProvider')]
    public function testAReleasedInstanceIsFreedAtOnce(callable $work): void
    {
        $db = new Database();
        $this->assertTrue($db->connectWithDriver('sqlite', ['path' => ':memory:']));
        $db->getDBAdapter()->exec('CREATE TABLE t (id int, n text)');
        $instance = WeakReference::create($db);
        $link = WeakReference::create($db->getDBAdapter());

        $this->withoutCycleCollector(static function () use (&$db, $work): void {
            $work($db);
            $db = null;
        });

        $this->assertNull($instance->get(), 'the Database is still referenced');
        $this->assertNull($link->get(), 'the connection is still referenced');
    }

    public function testManyReleasedInstancesDoNotPileUpServerSessions(): void
    {
        $watch = $this->pgsql();
        $watch->getDBAdapter()->exec('DROP TABLE IF EXISTS t');
        $watch->getDBAdapter()->exec('CREATE TABLE t (id int, n text)');
        $name = 'rz_session_' . \bin2hex(\random_bytes(4));
        $peak = 0;

        try {
            $this->withoutCycleCollector(function () use ($watch, $name, &$peak): void {
                for ($round = 0; $round < 10; $round++) {
                    foreach (self::statementProvider() as [$work]) {
                        $work($this->pgsql(['application_name' => $name]));
                        $peak = \max($peak, (int) $this->scalar($watch, "SELECT count(*) FROM pg_stat_activity WHERE application_name = '{$name}'"));
                    }
                }
            });
        } finally {
            $watch->getDBAdapter()->exec('DROP TABLE t');
        }

        // Not 0: the server needs a moment to end a session whose client has gone.
        $this->assertLessThan(10, $peak, 'sessions open at once over 120 released instances');
    }

    public function testAnExecutorOrResultSetKeepsItsStatement(): void
    {
        $db = new Database();
        $this->assertTrue($db->connectWithDriver('sqlite', ['path' => ':memory:']));

        $this->assertEquals([['a' => 1]], $db->prepare('SELECT 1 AS a')->getExecutor()->query()->fetchAll());

        $results = $db->prepare('SELECT 1 AS a')->getResultSet();
        $this->assertEquals([['a' => 1]], $results->collect('a')->lazyGroup());
        $this->assertEquals([1], $results->getCollection('a'));
    }

    public function testAStatementSharesItsStateWithItsResultSet(): void
    {
        $db = new Database();
        $this->assertTrue($db->connectWithDriver('sqlite', ['path' => ':memory:']));
        $statement = $db->prepare('SELECT 1 AS a');
        $results = $statement->getResultSet();

        $results->collect('a')->setParser(static function (array &$row): void {
            $row['a']++;
        }, true);

        $this->assertEquals([['a' => 2]], $statement->lazyGroup());
        $this->assertEquals([2], $results->getCollection('a'));
        $this->assertFalse($statement->getResultSet()->hasParser(), 'a once parser is used up on both sides');
    }

    #[DataProvider('sharedSessionProvider')]
    public function testAComponentWritesInsideTheCallersTransaction(string $name, bool $persistent): void
    {
        $this->inCallersTransaction($name, $persistent, function (Database $caller, PDO $component, string $table): void {
            $this->assertTrue($component->inTransaction());
            $component->exec("INSERT INTO {$table} VALUES (2)");
            $caller->rollback();

            $this->assertSame([], $this->ids($caller, $table), "the component's row belongs to the caller's transaction");
        });
    }

    #[DataProvider('sharedSessionProvider')]
    public function testAComponentNestsASavepointInTheCallersTransaction(string $name, bool $persistent): void
    {
        $this->inCallersTransaction($name, $persistent, function (Database $caller, PDO $component, string $table): void {
            $component->exec('SAVEPOINT component');
            $component->exec("INSERT INTO {$table} VALUES (2)");
            $component->exec('ROLLBACK TO SAVEPOINT component');
            $component->exec("INSERT INTO {$table} VALUES (3)");
            $component->exec('RELEASE SAVEPOINT component');
            $caller->commit();

            $this->assertEquals([1, 3], $this->ids($caller, $table));
        });
    }

    #[DataProvider('persistentProvider')]
    public function testPersistentConfigSharesTheSessionOnlyWhenTrue(mixed $persistent, bool $shared): void
    {
        $one = $this->pgsql(['persistent' => $persistent]);
        $two = $this->pgsql(['persistent' => $persistent]);

        $this->assertSame($shared, $this->scalar($one, 'SELECT pg_backend_pid()') === $this->scalar($two, 'SELECT pg_backend_pid()'));
    }

    /**
     * PDO still reports the dead transaction and would refuse to begin another on that link.
     */
    public function testANewTransactionStartsAfterALostOneWasEnded(): void
    {
        foreach (['rollback', 'commit'] as $end) {
            foreach (['beginTransaction', 'transaction'] as $begin) {
                $this->onALosableLink(function (Database $db, LosableDriver $driver) use ($end, $begin): void {
                    $db->beginTransaction();
                    $driver->lose();

                    try {
                        $db->{$end}();
                        $this->fail("the {$end} cannot reach the server");
                    } catch (TransactionException) {
                    }
                    $write = fn () => $db->prepare('INSERT INTO t VALUES (5)')->query();
                    if ('transaction' === $begin) {
                        $db->transaction($write);
                    } else {
                        $db->beginTransaction();
                        $write();
                        $db->commit();
                    }

                    $this->assertSame(1, $driver->reconnects);
                    $this->assertEquals([5], $this->ids($db, 't'));
                });
            }
        }
    }

    public function testAFailedReconnectIsReportedAsALostLinkAndTriedAgain(): void
    {
        $this->onALosableLink(function (Database $db, LosableDriver $driver): void {
            $db->beginTransaction();
            $driver->lose();

            try {
                $db->rollback();
                $this->fail('the rollback cannot reach the server');
            } catch (TransactionException) {
            }
            $driver->unreachable = true;

            try {
                $db->beginTransaction();
                $this->fail('no link to begin on');
            } catch (TransactionException $e) {
                $this->assertStringContainsString('link is lost', $e->getMessage());
            }
            $driver->unreachable = false;
            $db->beginTransaction();
            $db->commit();

            $this->assertSame(2, $driver->reconnects);
        });
    }

    /**
     * A COMMIT refused on a live link leaves its transaction open. What the caller then does
     * with the PDO is its own: neither a begin nor a retry may treat it as dead.
     */
    public function testACommitRefusedOnALiveLinkNeverCostsALaterPdoTransaction(): void
    {
        $this->onALosableLink(function (Database $db, LosableDriver $driver, PDO $watch): void {
            $pdo = $db->getDBAdapter();
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('CREATE TABLE p (id int PRIMARY KEY)');
            $pdo->exec('CREATE TABLE c (pid int REFERENCES p (id) DEFERRABLE INITIALLY DEFERRED)');
            $db->beginTransaction();
            $pdo->exec('INSERT INTO c VALUES (9)');

            try {
                $db->commit();
                $this->fail('the commit breaks the foreign key');
            } catch (TransactionException) {
            }
            $pdo->rollBack();
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO t VALUES (6)');

            try {
                $db->beginTransaction();
                $this->fail('PDO already holds a transaction');
            } catch (TransactionException) {
            }
            $this->assertTrue($pdo->inTransaction());
            $driver->lose();

            try {
                $db->prepare('INSERT INTO t VALUES (7)')->query();
                $this->fail('the write left its transaction');
            } catch (QueryException) {
            }
            $this->assertSame(0, $driver->reconnects);
            $driver->getAdapter()->lost = false;
            $pdo->commit();
            $this->assertEquals([6], $watch->query('SELECT id FROM t')->fetchAll(PDO::FETCH_COLUMN));
        });
    }

    private function assertDuplicateKeyIsReported(Database $db, string $table, int $id): void
    {
        $db->beginTransaction();
        $db->prepare("INSERT INTO {$table} VALUES ({$id})")->query();

        try {
            $db->prepare("INSERT INTO {$table} VALUES ({$id})")->query();
            $this->fail('a duplicate key must be reported');
        } catch (QueryException $e) {
            $this->assertStringContainsString('2013', $e->getMessage());
            $this->assertSame('23', \substr((string) $e->getPrevious()?->getCode(), 0, 2), $e->getMessage());
        }
        $this->assertTrue($db->inTransaction());
        $db->rollback();
        $this->assertSame([], $this->ids($db, $table));
    }

    /**
     * @param callable(Database, LosableDriver, PDO): void $work Gets the instance, its driver and a second link to the same file
     */
    private function onALosableLink(callable $work): void
    {
        $path = (string) \tempnam(\sys_get_temp_dir(), 'razy-losable');
        Database::registerDriver('losable', LosableDriver::class);
        $db = new Database();

        try {
            $this->assertTrue($db->connectWithDriver('losable', ['path' => $path]));
            $db->getDBAdapter()->exec('CREATE TABLE t (id int)');
            $driver = $db->getDriver();
            $this->assertInstanceOf(LosableDriver::class, $driver);
            $work($db, $driver, new PDO('sqlite:' . $path));
        } finally {
            unset($db, $driver);
            \unlink($path);
        }
    }

    private function withoutCycleCollector(callable $work): void
    {
        $enabled = \gc_enabled();
        \gc_disable();

        try {
            $work();
        } finally {
            if ($enabled) {
                \gc_enable();
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function pgsql(array $config = []): Database
    {
        $host = \getenv('RAZY_TEST_PGSQL_HOST');
        if (!$host) {
            $this->markTestSkipped('RAZY_TEST_PGSQL_HOST not set');
        }
        $db = new Database();
        $this->assertTrue($db->connectWithDriver('pgsql', $config + [
            'host' => $host,
            'port' => (int) (\getenv('RAZY_TEST_PGSQL_PORT') ?: 5432),
            'database' => \getenv('RAZY_TEST_PGSQL_DB') ?: 'razy_test',
            'username' => \getenv('RAZY_TEST_PGSQL_USER') ?: 'razy',
            'password' => \getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy',
        ]), 'Postgres connection');

        return $db;
    }

    /**
     * Opens the caller's transaction with row 1 in it, then resolves the component's connection by name.
     *
     * @param callable(Database, PDO, string): void $work
     */
    private function inCallersTransaction(string $name, bool $persistent, callable $work): void
    {
        $this->pgsql(); // skips without a server
        $url = \sprintf(
            'pgsql://%s:%s@%s:%d/%s',
            \rawurlencode(\getenv('RAZY_TEST_PGSQL_USER') ?: 'razy'),
            \rawurlencode(\getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy'),
            \getenv('RAZY_TEST_PGSQL_HOST'),
            (int) (\getenv('RAZY_TEST_PGSQL_PORT') ?: 5432),
            \getenv('RAZY_TEST_PGSQL_DB') ?: 'razy_test',
        );
        $resolve = static fn (string $as): Database => Database::getSharedInstance($as) ?? Database::fromUrl($url, $as, $persistent);
        $table = 'rz_session_' . \bin2hex(\random_bytes(4));
        $caller = $resolve('rz_session_caller');
        $caller->getDBAdapter()->exec("CREATE TABLE {$table} (id int)");

        try {
            $caller->beginTransaction();
            $caller->getDBAdapter()->exec("INSERT INTO {$table} VALUES (1)");
            $work($caller, $resolve($name)->getDBAdapter(), $table);
        } finally {
            $caller->getDBAdapter()->exec('ROLLBACK');
            $caller->getDBAdapter()->exec("DROP TABLE IF EXISTS {$table}");
            Database::resetInstances();
        }
    }

    /**
     * @return list<mixed>
     */
    private function ids(Database $db, string $table): array
    {
        return $db->getDBAdapter()->query("SELECT id FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    }

    private function scalar(Database $db, string $sql): mixed
    {
        return $db->getDBAdapter()->query($sql)->fetchColumn();
    }
}
