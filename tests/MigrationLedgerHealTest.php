<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\MigrationManager;
use Razy\Database\Query;
use Razy\Database\Statement;
use RuntimeException;

/**
 * RZ-G1 status (PR 1), on SQLite: the locked migrate adds the ledger `atomic`
 * column to an old ledger. A duplicate-column failure is tolerated only when
 * the column is there afterwards (another runner added it); any other ALTER
 * failure is rethrown before a migration file runs. A value in the column
 * still reads null: PR 1 claims no atomicity. PostgreSQL uses
 * `ADD COLUMN IF NOT EXISTS`, tested in MigrationStatusPostgresTest.
 */
#[CoversClass(MigrationManager::class)]
class MigrationLedgerHealTest extends TestCase
{
    private const SCOPE = 'rz_demo/heal';

    private const FILE = '2026_12_19_000001_RzHeal';

    private const NEXT = '2026_12_19_000002_RzHealNext';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = \sys_get_temp_dir() . '/razy_heal_' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir, 0o700, true);
        $this->writeFile(self::FILE, 'CREATE TABLE rz_heal_a (id INTEGER PRIMARY KEY)');
    }

    protected function tearDown(): void
    {
        foreach (\array_diff(\scandir($this->dir) ?: [], ['.', '..']) as $file) {
            @\unlink("{$this->dir}/{$file}");
        }
        @\rmdir($this->dir);
        parent::tearDown();
    }

    public function testAColumnAddedByAnotherRunnerJustBeforeTheAlterIsTolerated(): void
    {
        $db = $this->database(static function (PDO $pdo): void {
            $pdo->exec('ALTER TABLE razy_migrations ADD COLUMN atomic SMALLINT NULL');
        });
        $this->createOldLedger($db);
        $this->writeFile(self::NEXT, 'CREATE TABLE rz_heal_b (id INTEGER PRIMARY KEY)');

        $this->assertSame([self::NEXT], $this->manager($db)->migrate());

        $this->assertTrue($db->fired, 'the race was not injected');
        $this->assertSame(1, \array_count_values($this->columns($db))['atomic'] ?? 0);
    }

    public function testAnAlterFailureThatIsNotADuplicateColumnIsRethrownBeforeAnyFile(): void
    {
        $db = $this->database(static function (): void {
            throw new RuntimeException('rz-demo: injected ALTER failure');
        });
        $this->createOldLedger($db);
        $this->writeFile(self::NEXT, 'CREATE TABLE rz_heal_b (id INTEGER PRIMARY KEY)');

        try {
            $this->manager($db)->migrate();
            $this->fail('migrate() hid an ALTER failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('injected ALTER failure', $e->getMessage());
        }

        $this->assertNotContains('atomic', $this->columns($db));
        $this->assertSame(0, (int) $db->getDBAdapter()->query("SELECT count(*) FROM sqlite_master WHERE name = 'rz_heal_b'")->fetchColumn(), 'a migration file ran');
    }

    public function testAnAtomicValueInTheLedgerStillReadsNull(): void
    {
        $db = $this->database(null);
        $manager = $this->manager($db);
        $manager->migrate();
        $db->getDBAdapter()->exec('UPDATE razy_migrations SET atomic = 1');

        $this->assertNull($manager->getStatus()[0]['atomic']);
    }

    /**
     * A SQLite connection that runs $onAlter once, just before the ledger ALTER that adds `atomic`.
     *
     * @param (callable(PDO): void)|null $onAlter
     */
    private function database(?callable $onAlter): Database
    {
        $db = new class('rz_heal_' . \bin2hex(\random_bytes(4))) extends Database {
            public bool $fired = false;

            /** @var (callable(PDO): void)|null */
            public $onAlter;

            public function execute(Statement $statement): Query
            {
                if ($this->onAlter !== null && !$this->fired && \preg_match('/^ALTER TABLE .* ADD COLUMN .*atomic/i', $statement->getSyntax()) === 1) {
                    $this->fired = true;
                    ($this->onAlter)($this->getDBAdapter());
                }

                return parent::execute($statement);
            }
        };
        $db->onAlter = $onAlter;
        $this->assertTrue($db->connectWithDriver('sqlite', ['database' => $this->dir . '/heal.sqlite']));

        return $db;
    }

    private function manager(Database $db): MigrationManager
    {
        $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($this->dir);

        return $manager;
    }

    /** The pre-RZ-G1 ledger (scope and checksum, no atomic) with FILE applied. */
    private function createOldLedger(Database $db): void
    {
        $pdo = $db->getDBAdapter();
        $pdo->exec('CREATE TABLE razy_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration VARCHAR(255) NOT NULL, '
            . "batch INTEGER NOT NULL, executed_at DATETIME DEFAULT CURRENT_TIMESTAMP, scope VARCHAR(190) NOT NULL DEFAULT '', "
            . "checksum VARCHAR(64) NOT NULL DEFAULT '')");
        $pdo->exec('CREATE TABLE rz_heal_a (id INTEGER PRIMARY KEY)');
        $pdo->prepare("INSERT INTO razy_migrations (migration, batch, scope, checksum) VALUES (?, 1, ?, '')")->execute([self::FILE, self::SCOPE]);
    }

    /** @return list<string> */
    private function columns(Database $db): array
    {
        return \array_column($db->getDBAdapter()->query('PRAGMA table_info("razy_migrations")')->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    private function writeFile(string $name, string $sql): void
    {
        \file_put_contents("{$this->dir}/{$name}.php", "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . '    public function up(\Razy\Database\SchemaBuilder $schema): void { $schema->raw(' . \var_export($sql, true) . "); }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void { }\n};\n");
    }
}
