<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\MigrationLedgerReader;
use Razy\Database\MigrationManager;
use RuntimeException;
use Throwable;

/**
 * RZ-G1 status (PR 1) on real PostgreSQL: read-only status paths, the ledger
 * `atomic` column, an old ledger without it, and read failures by ROLE and
 * PRIVILEGE (never read as a missing column).
 *
 * Isolation as in MigrationAtomicityTest: every test creates a database named
 * rzg1_<16 hex> and roles named rzg1r_<16 hex> (synthetic, random password),
 * works only there, and drops exactly those names at the end. Skipped without
 * RAZY_TEST_PGSQL_HOST, without CREATEDB/CREATEROLE, or before PostgreSQL 13.
 * Messages never carry host, port, user, password or DSN.
 */
#[CoversClass(MigrationLedgerReader::class)]
#[CoversClass(MigrationManager::class)]
#[Group('migration-status')]
class MigrationStatusPostgresTest extends TestCase
{
    private const SCOPE = 'rz_demo/status';

    private const FILE = '2026_12_19_000001_RzStatus';

    private const ISOLATED = '/^rzg1_[0-9a-f]{16}$/D';

    private const ROLE = '/^rzg1r_[0-9a-f]{16}$/D';

    private ?Database $admin = null;

    private ?string $isolated = null;

    /** @var list<string> */
    private array $roles = [];

    /** @var list<string> */
    private array $dirs = [];

    private Database $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createIsolatedDatabase();
        $this->owner = $this->connect($this->isolated);
        $this->assertTrue($this->isolated === $this->owner->getDBAdapter()->query('SELECT current_database()')->fetchColumn(), 'refusing to run: not the isolated database');
    }

    protected function tearDown(): void
    {
        unset($this->owner);
        $this->dropIsolated();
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

    #[DataProvider('readPaths')]
    public function testAStatusPathOnAFreshDatabaseCreatesNothing(string $method): void
    {
        $this->manager($this->owner)->{$method}();

        $this->assertSame([], $this->userTables(), "{$method}() created a table");
        $this->assertSame([], $this->writes($this->owner), "{$method}() issued DDL or a write");
    }

    public function testMigrateCreatesANullableSmallintAtomicColumnAndWritesNull(): void
    {
        $manager = $this->manager($this->owner);
        $manager->migrate();

        $type = $this->pdo()->query("SELECT format_type(atttypid, atttypmod) || '/' || (NOT attnotnull)::text FROM pg_attribute "
            . "WHERE attrelid = 'razy_migrations'::regclass AND attname = 'atomic'")->fetchColumn();
        $this->assertSame('smallint/true', $type);
        $this->assertSame([true], $this->pdo()->query('SELECT atomic IS NULL FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));
        $row = $manager->getStatus()[0];
        $this->assertSame(['applied', null], [$row['state'], $row['atomic']]);
    }

    /** Case (a), as the table owner: the column is absent, status reads null, nothing is altered or written. */
    public function testAnOldLedgerReadByItsOwnerIsNullAndUnchanged(): void
    {
        $this->createOldLedger();
        $before = $this->fingerprint();

        $this->assertOldLedgerReadsNull($this->owner);
        $this->assertSame([], $this->writes($this->owner), 'a status path issued DDL or a write');
        $this->assertSame($before, $this->fingerprint(), 'the old ledger changed (definition, rows or catalog row)');
    }

    /** Case (a), as a role that may read the ledger and the catalog, nothing more. */
    public function testAnOldLedgerReadByAReadOnlyRoleIsNullAndUnchanged(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $before = $this->fingerprint();

        $this->assertOldLedgerReadsNull($this->asRole($role));
        $this->assertSame($before, $this->fingerprint());
    }

    /** Case (b): no privilege on the ledger. The catalog still sees the table and its columns; the SELECT fails. */
    #[DataProvider('readPaths')]
    public function testARoleWithoutPrivilegeOnTheLedgerIsAReadFailure(string $method): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $db = $this->asRole($role);
        $reader = new MigrationLedgerReader($db, 'razy_migrations', 'razy_migration_meta', self::SCOPE);
        $this->assertTrue($reader->tableExists('razy_migrations'), 'the catalog is not privilege-filtered');
        $this->assertContains('migration', $reader->ledgerColumns());

        $this->assertReadFailure(fn () => $this->manager($db)->{$method}(), 'permission denied', $method);
    }

    /** Case (b): the catalog result itself cannot be read (pg_attribute revoked in this database). */
    public function testARoleThatCannotReadTheColumnCatalogIsAReadFailureNeverAMissingColumn(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $this->pdo()->exec('REVOKE SELECT ON pg_catalog.pg_attribute FROM PUBLIC');
        $db = $this->asRole($role);
        $this->assertSame(1, (int) $db->getDBAdapter()->query('SELECT count(*) FROM razy_migrations')->fetchColumn(), 'case (c): the role CAN select the ledger');

        $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), 'pg_attribute', 'getStatus');
        $this->assertReadFailure(fn () => $this->manager($db)->verifyChecksums(), 'pg_attribute', 'verifyChecksums');
    }

    /** Case (b): the table lookup function is not executable. */
    public function testARoleThatCannotResolveTheTableIsAReadFailureNeverAMissingTable(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $this->pdo()->exec('REVOKE EXECUTE ON FUNCTION pg_catalog.to_regclass(text) FROM PUBLIC');

        $this->assertReadFailure(fn () => $this->manager($this->asRole($role))->getStatus(), 'to_regclass', 'getStatus');
    }

    /** Column privileges without `atomic`: the catalog shows the column, selecting it is refused, so a read failure. */
    public function testColumnPrivilegesWithoutTheAtomicColumnAreAReadFailureNotNull(): void
    {
        $this->manager($this->owner)->migrate();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT (id, migration, batch, executed_at, scope, checksum) ON razy_migrations TO {$role}");

        $this->assertReadFailure(fn () => $this->manager($this->asRole($role))->getStatus(), 'permission denied', 'getStatus');
    }

    public function testALedgerQueryErrorIsAReadFailure(): void
    {
        $this->pdo()->exec('CREATE TABLE razy_migrations (id serial PRIMARY KEY, migration text, scope text, checksum text)');

        $this->assertReadFailure(fn () => $this->manager($this->owner)->getStatus(), 'batch', 'getStatus');
    }

    public function testTheNextLockedMigrateAddsTheColumnToAnOldLedger(): void
    {
        $this->createOldLedger();

        $this->assertSame([], $this->manager($this->owner)->migrate());

        $this->assertSame(1, (int) $this->pdo()->query("SELECT count(*) FROM pg_attribute WHERE attrelid = 'razy_migrations'::regclass AND attname = 'atomic'")->fetchColumn());
        $this->assertSame([true], $this->pdo()->query('SELECT atomic IS NULL FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function assertOldLedgerReadsNull(Database $db): void
    {
        $manager = $this->manager($db);
        $row = $manager->getStatus()[0];

        $this->assertSame([self::FILE, true, 'applied', null], [$row['name'], $row['applied'], $row['state'], $row['atomic']]);
        $this->assertSame([], $manager->verifyChecksums());
        $this->assertSame([self::FILE], $manager->getApplied());
        $this->assertSame([], $manager->getPending());
        $this->assertTrue($manager->isUpToDate());
        $this->assertSame([], $this->writes($db));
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

    /** Definition, rows (with xmin and ctid, so an UPDATE shows) and the pg_class row version of both tables. */
    private function fingerprint(): string
    {
        $parts = [];
        foreach (['razy_migrations', 'razy_migration_meta'] as $table) {
            $parts[] = $this->pdo()->query("SELECT string_agg(attname || ':' || format_type(atttypid, atttypmod), ',' ORDER BY attnum) "
                . "FROM pg_attribute WHERE attrelid = '{$table}'::regclass AND attnum > 0 AND NOT attisdropped")->fetchColumn();
            $parts[] = $this->pdo()->query("SELECT xmin::text || '/' || relfilenode FROM pg_class WHERE oid = '{$table}'::regclass")->fetchColumn();
            $parts[] = \json_encode($this->pdo()->query("SELECT xmin::text AS x, ctid::text AS c, * FROM {$table} ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC));
        }

        return \implode("\n", $parts);
    }

    /** @return list<string> */
    private function userTables(): array
    {
        return $this->pdo()->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> statements Razy sent that are not reads */
    private function writes(Database $db): array
    {
        return \array_values(\array_filter($db->getQueried(), static fn (string $sql): bool => \preg_match('/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|GRANT|REVOKE)\b/i', $sql) === 1));
    }

    private function manager(Database $db): MigrationManager
    {
        $manager = new MigrationManager($db, self::SCOPE, lockTimeout: 0);
        $manager->addPath($this->dirs[0] ?? $this->migrationDir());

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
        \file_put_contents("{$dir}/" . self::FILE . '.php', "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . "    public function up(\\Razy\\Database\\SchemaBuilder \$schema): void { \$schema->raw('CREATE TABLE rz_status_a (id integer PRIMARY KEY)'); }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void { }\n};\n");

        return $dir;
    }

    private function pdo(): PDO
    {
        return $this->owner->getDBAdapter();
    }

    /** A LOGIN role with a random password and no privilege beyond CONNECT on the isolated database. */
    private function createRole(): string
    {
        $role = 'rzg1r_' . \bin2hex(\random_bytes(8));
        $this->assertSame(1, \preg_match(self::ROLE, $role));
        $password = \bin2hex(\random_bytes(16));
        try {
            $this->admin->getDBAdapter()->exec("CREATE ROLE {$role} LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD '{$password}'");
        } catch (PDOException) {
            $this->markTestSkipped('the test role cannot create roles (CREATEROLE is required)');
        }
        $this->roles[$role] = $password;

        return $role;
    }

    private function asRole(string $role): Database
    {
        return $this->connect($this->isolated, $role, $this->roles[$role]);
    }

    /**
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
        $valid = \preg_match('#^[A-Za-z0-9._:/-]{1,200}$#D', $host) === 1 && \preg_match('/^[0-9]{1,5}$/D', $port) === 1
            && \preg_match('/^[A-Za-z0-9_.-]{1,63}$/D', $admin) === 1 && \preg_match('/^[A-Za-z0-9_.-]{1,63}$/D', $user) === 1;
        if (!$valid) {
            $this->fail('a RAZY_TEST_PGSQL_* value has an unsupported format (values are never printed)');
        }

        return ['host' => $host, 'port' => (int) $port, 'admin' => $admin, 'username' => $user, 'password' => \getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy'];
    }

    private function connect(string $database, ?string $user = null, ?string $password = null): Database
    {
        $s = $this->settings();
        $db = new Database('rz_status_pg_' . \bin2hex(\random_bytes(4)));
        $ok = $db->connectWithDriver('pgsql', ['host' => $s['host'], 'port' => $s['port'], 'database' => $database,
            'username' => $user ?? $s['username'], 'password' => $password ?? $s['password']]);
        if (!$ok) {
            $this->fail('could not connect to the test PostgreSQL (connection details are never printed)');
        }

        return $db;
    }

    private function createIsolatedDatabase(): void
    {
        $admin = $this->connect($this->settings()['admin']);
        $pdo = $admin->getDBAdapter();
        if ((int) $pdo->query('SHOW server_version_num')->fetchColumn() < 130000) {
            $this->markTestSkipped('PostgreSQL 13 or later is required (DROP DATABASE ... WITH (FORCE))');
        }
        $name = 'rzg1_' . \bin2hex(\random_bytes(8));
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

    /** Drop the generated database, then the generated roles; only names matching the generated patterns. */
    private function dropIsolated(): void
    {
        [$name, $admin, $roles] = [$this->isolated, $this->admin, $this->roles];
        [$this->isolated, $this->admin, $this->roles] = [null, null, []];
        if ($admin === null) {
            return;
        }
        $pdo = $admin->getDBAdapter();
        if ($name !== null && \preg_match(self::ISOLATED, $name) === 1) {
            $this->retry(fn () => $pdo->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)'), "database {$name}");
        }
        foreach (\array_keys($roles) as $role) {
            if (\preg_match(self::ROLE, $role) === 1) {
                $this->retry(fn () => $pdo->exec("DROP ROLE IF EXISTS {$role}"), "role {$role}");
            }
        }
    }

    private function retry(callable $drop, string $what): void
    {
        for ($try = 0; $try < 40; ++$try) {
            try {
                $drop();

                return;
            } catch (PDOException) {
                \usleep(100_000);
            }
        }

        throw new RuntimeException("could not drop the isolated test {$what}; drop it by hand");
    }
}
