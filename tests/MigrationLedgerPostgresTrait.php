<?php

/**
 * Shared fixture of the RZ-G1 status tests on PostgreSQL: one migration file,
 * a pre-RZ-G1 ledger (no `atomic` column) that records it, a manager on any
 * connection, and the assertions both test classes use.
 *
 * This file is part of Razy.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use Razy\Database;
use Razy\Database\MigrationManager;
use Throwable;

trait MigrationLedgerPostgresTrait
{
    use PostgresIsolationTrait;

    private const SCOPE = 'rz_demo/status';

    private const FILE = '2026_12_19_000001_RzStatus';

    /** @var list<string> */
    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openIsolated();
    }

    protected function tearDown(): void
    {
        $this->closeIsolated();
        foreach ($this->dirs as $dir) {
            foreach (\array_diff(\scandir($dir) ?: [], ['.', '..']) as $file) {
                @\unlink("{$dir}/{$file}");
            }
            @\rmdir($dir);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readPaths(): array
    {
        return ['getStatus' => ['getStatus'], 'verifyChecksums' => ['verifyChecksums'], 'getApplied' => ['getApplied'], 'getPending' => ['getPending'], 'isUpToDate' => ['isUpToDate']];
    }

    private function assertReadFailure(callable $read, string $needle, string $method): void
    {
        try {
            $result = $read();
        } catch (Throwable $e) {
            $this->assertStringContainsString($needle, $e->getMessage(), "{$method}(): unexpected failure");

            return;
        }

        $this->fail("{$method}() returned instead of failing: " . \json_encode($result));
    }

    /** Pre-RZ-G1 ledger (no atomic column) and manifest, FILE recorded with its real checksum and a matching manifest. */
    private function createOldLedger(): void
    {
        $dir = $this->migrationDir();
        $hash = (string) \hash_file('sha256', "{$dir}/" . self::FILE . '.php');
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE razy_migrations (id SERIAL PRIMARY KEY, migration VARCHAR(255) NOT NULL, batch INTEGER NOT NULL, '
            . "executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, scope VARCHAR(190) NOT NULL DEFAULT '', checksum VARCHAR(64) NOT NULL DEFAULT '')");
        $pdo->exec('CREATE TABLE razy_migration_meta (scope VARCHAR(190) NOT NULL PRIMARY KEY, manifest VARCHAR(64) NOT NULL, '
            . 'updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE rz_status_a (id integer PRIMARY KEY)');
        $pdo->prepare('INSERT INTO razy_migrations (migration, batch, scope, checksum) VALUES (?, 1, ?, ?)')->execute([self::FILE, self::SCOPE, $hash]);
        $pdo->prepare('INSERT INTO razy_migration_meta (scope, manifest) VALUES (?, ?)')
            ->execute([self::SCOPE, \hash('sha256', self::FILE . ':' . $hash)]);
    }

    /** Definition, rows (with xmin and ctid, so an UPDATE shows) and catalog rows of the ledger, the manifest and every public relation. */
    private function fingerprint(): string
    {
        return $this->catalogFingerprint('razy_migrations', 'razy_migration_meta');
    }

    private function manager(Database $db): MigrationManager
    {
        $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($this->migrationDir());

        return $manager;
    }

    private function migrationDir(): string
    {
        if (isset($this->dirs[0])) {
            return $this->dirs[0];
        }
        $dir = \sys_get_temp_dir() . '/razy_status_pg_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o700, true);
        $this->dirs[] = $dir;
        $this->writeMigration(self::FILE, 'CREATE TABLE rz_status_a (id integer PRIMARY KEY)');

        return $dir;
    }

    private function writeMigration(string $name, string $sql): void
    {
        \file_put_contents($this->migrationDir() . "/{$name}.php", "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . '    public function up(\Razy\Database\SchemaBuilder $schema): void { $schema->raw(' . \var_export($sql, true) . "); }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void { }\n};\n");
    }
}
