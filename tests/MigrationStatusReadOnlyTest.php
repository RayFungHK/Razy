<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\Driver\SQLite;
use Razy\Database\MigrationLedgerReader;
use Razy\Database\MigrationManager;
use Razy\Database\MigrationStatusExit;
use Razy\Database\Query;
use Razy\Database\Statement;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * RZ-G1 status (PR 1), on SQLite (no server needed): the status paths are
 * read-only, `state` / `atomic` keys, the ledger `atomic` column written as
 * NULL under the lock, a ledger without that column read as null with no DDL
 * and no write, a failed read never taken for an empty ledger, and the
 * `migrate --status` exit-code rule. The PostgreSQL half (roles, privileges,
 * catalog) is MigrationStatusPostgresTest.
 */
#[CoversClass(MigrationManager::class)]
#[CoversClass(MigrationLedgerReader::class)]
#[CoversClass(MigrationStatusExit::class)]
class MigrationStatusReadOnlyTest extends TestCase
{
    private const SCOPE = 'rz_demo/status';

    private const FILE = '2026_12_19_000001_RzStatus';

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach (\array_reverse($this->dirs) as $dir) {
            foreach (\array_diff(\scandir($dir) ?: [], ['.', '..']) as $file) {
                @\unlink("{$dir}/{$file}");
            }
            @\rmdir($dir);
        }
        $this->dirs = [];
        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readPaths(): array
    {
        return [
            'getStatus' => ['getStatus'],
            'verifyChecksums' => ['verifyChecksums'],
            'getApplied' => ['getApplied'],
            'getAppliedWithChecksum' => ['getAppliedWithChecksum'],
            'getPending' => ['getPending'],
            'isUpToDate' => ['isUpToDate'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failingReads(): array
    {
        return ['getStatus' => ['getStatus'], 'verifyChecksums' => ['verifyChecksums'], 'getApplied' => ['getApplied'], 'isUpToDate' => ['isUpToDate']];
    }

    /**
     * @return array<string, array{int, int, bool, int}>
     */
    public static function exitCases(): array
    {
        return [
            'drift, no --check' => [1, 0, false, 1],
            'drift and pending, --check: 1 wins' => [1, 3, true, 1],
            'read failure and pending, plain' => [2, 4, false, 1],
            'pending, plain --status stays 0' => [0, 3, false, 0],
            'pending, --check is exactly 2' => [0, 3, true, 2],
            'nothing pending, --check is 0' => [0, 0, true, 0],
            'nothing at all' => [0, 0, false, 0],
        ];
    }

    #[DataProvider('readPaths')]
    public function testEveryStatusPathOnAFreshDatabaseCreatesNoTableAndIssuesNoWrite(string $method): void
    {
        [$db, $manager] = $this->fresh();

        $manager->{$method}();

        $this->assertSame([], $this->tables($db), "{$method}() created a table");
        $this->assertSame([], $this->writesIn($db), "{$method}() issued a write");
    }

    public function testStatusOnAFreshDatabaseReadsEveryFilePendingWithStateAndAtomicKeys(): void
    {
        [, $manager] = $this->fresh();

        $row = $manager->getStatus()[0];

        $this->assertSame(self::FILE, $row['name']);
        $this->assertFalse($row['applied']);
        $this->assertSame('pending', $row['state']);
        $this->assertArrayHasKey('atomic', $row);
        $this->assertNull($row['atomic']);
        $this->assertSame([self::FILE], \array_keys($manager->getPending()));
    }

    public function testIsUpToDateKeepsItsAnswersWithoutDdl(): void
    {
        [$db, $manager, $dir] = $this->fresh();

        $this->assertFalse($manager->isUpToDate(), 'pending file = not up to date');
        $this->assertSame([], $this->tables($db));
        $manager->migrate();
        $this->assertTrue($manager->isUpToDate(), 'applied = up to date');
        $this->writeFile($dir, '2026_12_19_000002_RzStatusNext', 'CREATE TABLE rz_status_b (id INTEGER PRIMARY KEY)');
        $before = $this->schema($db);
        $db->getDBAdapter()->exec('DROP TABLE razy_migration_meta'); // manifest gone: the per-file answer must still hold
        $this->assertFalse($manager->isUpToDate(), 'a new file re-opens readiness');
        $this->assertNotContains('razy_migration_meta', $this->tables($db), 'isUpToDate() must not recreate the manifest table');
        unset($before['razy_migration_meta']);
        $this->assertSame($before, $this->schema($db));
    }

    public function testTheFirstMigrateCreatesTheAtomicColumnAndWritesNull(): void
    {
        [$db, $manager] = $this->fresh();

        $manager->migrate();

        $this->assertContains('atomic', $this->columns($db, 'razy_migrations'));
        $this->assertSame([null], $db->getDBAdapter()->query('SELECT atomic FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));
        $row = $manager->getStatus()[0];
        $this->assertSame('applied', $row['state']);
        $this->assertTrue($row['applied']);
        $this->assertNull($row['atomic'], 'a row written by this release is not claimed atomic');
    }

    public function testAnOldLedgerWithoutTheAtomicColumnReadsNullWithNoDdlAndNoWrite(): void
    {
        [$db, $manager] = $this->fresh();
        $this->createOldLedger($db, applied: true);
        $schemaBefore = $this->schema($db);
        $rowsBefore = $this->ledgerDump($db);
        $logStart = \count($db->getQueried());

        $status = $manager->getStatus();
        $manager->verifyChecksums();
        $manager->getApplied();
        $manager->isUpToDate();

        $this->assertSame('applied', $status[0]['state']);
        $this->assertNull($status[0]['atomic']);
        $this->assertSame($schemaBefore, $this->schema($db), 'the old ledger was altered');
        $this->assertSame($rowsBefore, $this->ledgerDump($db), 'the old ledger was written');
        $this->assertSame([], $this->writesIn($db, $logStart), 'a status path issued DDL or a write');
        $this->assertNotContains('atomic', $this->columns($db, 'razy_migrations'));
    }

    public function testTheNextLockedMigrateAddsTheColumnToAnOldLedger(): void
    {
        [$db, $manager] = $this->fresh();
        $this->createOldLedger($db, applied: true);

        $this->assertSame([], $manager->migrate());

        $this->assertContains('atomic', $this->columns($db, 'razy_migrations'));
        $this->assertSame([null], $db->getDBAdapter()->query('SELECT atomic FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));
    }

    #[DataProvider('failingReads')]
    public function testALedgerQueryErrorIsAReadFailureNeverAnEmptyLedger(string $method): void
    {
        [$db, $manager] = $this->fresh();
        // A ledger the SELECT cannot read (no batch column): the catalog answers, the ledger query fails.
        $db->getDBAdapter()->exec('CREATE TABLE razy_migrations (id INTEGER PRIMARY KEY, migration TEXT, scope TEXT, checksum TEXT)');

        try {
            $manager->{$method}();
            $this->fail("{$method}() read a broken ledger as empty");
        } catch (Throwable $e) {
            $this->assertStringContainsString('batch', $e->getMessage());
        }
    }

    /**
     * A custom driver type gets the default (SQLite) catalog branch, as it gets the SQLite DDL in
     * ensureTrackingTable(). Here its server is SQLite, so the branch answers; a server that cannot answer it is a
     * read failure (the reader never catches).
     */
    public function testACustomDriverTypeUsesTheDefaultCatalogBranch(): void
    {
        $stub = new class() extends SQLite {
            public function getType(): string
            {
                return 'rzdemocustom';
            }
        };
        Database::registerDriver('rzdemocustom', $stub::class);
        try {
            $dir = $this->dir();
            $this->writeFile($dir, self::FILE, 'CREATE TABLE rz_status_a (id INTEGER PRIMARY KEY)');
            $db = new Database('rz_status_' . \bin2hex(\random_bytes(4)));
            $this->assertTrue($db->connectWithDriver('rzdemocustom', ['database' => $dir . '/custom.sqlite']));
            $this->assertSame('rzdemocustom', $db->getDriverType());
            $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
            $manager->addPath($dir);

            $this->assertSame('pending', $manager->getStatus()[0]['state']);
            $this->assertSame([], $this->tables($db));
            $manager->migrate();
            $this->assertSame('applied', $manager->getStatus()[0]['state']);
            $this->assertNull($manager->getStatus()[0]['atomic']);
        } finally {
            $registry = new ReflectionProperty(Database::class, 'driverRegistry');
            $drivers = $registry->getValue();
            unset($drivers['rzdemocustom']);
            $registry->setValue(null, $drivers);
        }
    }

    /** A table-catalog read that fails is a read failure, never a missing ledger (every file pending). */
    public function testAFailedTableCatalogReadIsAReadFailureNeverAMissingLedger(): void
    {
        $dir = $this->dir();
        $this->writeFile($dir, self::FILE, 'CREATE TABLE rz_status_a (id INTEGER PRIMARY KEY)');
        $db = new class('rz_status_' . \bin2hex(\random_bytes(4))) extends Database {
            public function execute(Statement $statement): Query
            {
                if (\str_contains($statement->getSyntax(), 'sqlite_master')) {
                    throw new RuntimeException('rz-demo: injected catalog failure');
                }

                return parent::execute($statement);
            }
        };
        $this->assertTrue($db->connectWithDriver('sqlite', ['database' => $dir . '/status.sqlite']));
        $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($dir);

        $this->expectExceptionMessage('injected catalog failure');
        $manager->getStatus();
    }

    #[DataProvider('exitCases')]
    public function testTheStatusExitCodeRule(int $attention, int $pending, bool $check, int $expected): void
    {
        $this->assertSame($expected, MigrationStatusExit::code($attention, $pending, $check));
    }

    /**
     * The case RZ-G1 PR 1 moved out of the rz-g1-contract group is pinned whole (proposal §10: moved, never weakened):
     * the SHA-256 of its body, arrange lines included, from `public function` to its closing brace. Any edit (an
     * assertion, or getStatus() swapped for a literal) fails here and has to be made on purpose, with a new hash.
     * It must also not be back in the group or behind the opt-in guard.
     */
    public function testTheMovedContractCaseIsUnchangedAndLeftTheGroup(): void
    {
        $source = (string) \file_get_contents(__DIR__ . '/MigrationAtomicityTest.php');
        $start = \strpos($source, '    public function testContractStatusNeverModifiesTheDatabase(): void');
        $this->assertIsInt($start);
        $end = (int) \strpos($source, "\n    }\n", $start) + 6;
        $body = \substr($source, $start, $end - $start);
        $before = \substr($source, \max(0, $start - 300), 300);

        $this->assertSame('554df4b357c39d4397f64730cbd774502929e455b4b44a7ecdf3565ea02c100c', \hash('sha256', $body), "the moved case changed:\n{$body}");
        $this->assertSame(5, \substr_count($body, '$this->assert'), 'exactly the five original assertions');
        $this->assertStringNotContainsString('requireContract', $body);
        $this->assertStringNotContainsString("#[Group('rz-g1-contract')]", \substr($before, (int) \strrpos($before, '}')));
    }

    // ── Helpers ──────────────────────────────────────────────────────

    /**
     * @return array{Database, MigrationManager, string}
     */
    private function fresh(): array
    {
        $dir = $this->dir();
        $this->writeFile($dir, self::FILE, 'CREATE TABLE rz_status_a (id INTEGER PRIMARY KEY)');
        $db = new Database('rz_status_' . \bin2hex(\random_bytes(4)));
        $this->assertTrue($db->connectWithDriver('sqlite', ['database' => $dir . '/status.sqlite']));
        $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($dir);

        return [$db, $manager, $dir];
    }

    /** The pre-RZ-G1 ledger shape (scope and checksum, no atomic), optionally with FILE recorded. */
    private function createOldLedger(Database $db, bool $applied): void
    {
        $pdo = $db->getDBAdapter();
        $pdo->exec('CREATE TABLE razy_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration VARCHAR(255) NOT NULL, '
            . "batch INTEGER NOT NULL, executed_at DATETIME DEFAULT CURRENT_TIMESTAMP, scope VARCHAR(190) NOT NULL DEFAULT '', "
            . "checksum VARCHAR(64) NOT NULL DEFAULT '')");
        $pdo->exec('CREATE TABLE razy_migration_meta (scope VARCHAR(190) NOT NULL PRIMARY KEY, manifest VARCHAR(64) NOT NULL, '
            . 'updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE rz_status_a (id INTEGER PRIMARY KEY)');
        if ($applied) {
            $stmt = $pdo->prepare('INSERT INTO razy_migrations (migration, batch, scope, checksum) VALUES (?, 1, ?, ?)');
            $stmt->execute([self::FILE, self::SCOPE, '']);
        }
    }

    /** @return list<string> */
    private function tables(Database $db): array
    {
        return $db->getDBAdapter()->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string, string> table => its CREATE statement */
    private function schema(Database $db): array
    {
        return $db->getDBAdapter()->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return list<string> */
    private function columns(Database $db, string $table): array
    {
        return \array_column($db->getDBAdapter()->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    /** @return list<array<string, mixed>> */
    private function ledgerDump(Database $db): array
    {
        return $db->getDBAdapter()->query('SELECT * FROM razy_migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Statements Razy sent through Database::execute() that are not reads.
     *
     * @return list<string>
     */
    private function writesIn(Database $db, int $from = 0): array
    {
        return \array_values(\array_filter(
            \array_slice($db->getQueried(), $from),
            static fn (string $sql): bool => \preg_match('/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) === 1,
        ));
    }

    private function dir(): string
    {
        $dir = \sys_get_temp_dir() . '/razy_status_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o700, true);
        $this->dirs[] = $dir;

        return $dir;
    }

    private function writeFile(string $dir, string $name, string $sql): void
    {
        \file_put_contents("{$dir}/{$name}.php", "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . "    public function up(\\Razy\\Database\\SchemaBuilder \$schema): void\n    {\n"
            . '        $schema->raw(' . \var_export($sql, true) . ");\n    }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void\n    {\n    }\n};\n");
    }
}
