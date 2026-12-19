<?php

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * RZ-G1 status (PR 1) through the real `migrate` CLI on real PostgreSQL (a
 * phar from this checkout's src/, PharInstallTrait; isolation:
 * PostgresIsolationTrait). Pins:
 * - a ledger the role may not reach (no USAGE on its schema) is exit 1, with
 *   and without --check, never 0 or 2; the owner and a read-only role still
 *   see the drift;
 * - `--check` without `--status` exits 1 before anything is written: no
 *   ledger, no DDL, no row, no migration file run; a normal migrate then works;
 * - a non-owner's first migrate on an old ledger fails before any file runs.
 */
#[CoversNothing]
#[Group('migration-status')]
class MigrateCliPostgresTest extends TestCase
{
    use PharInstallTrait {
        setUp as private installPhar;
    }
    use PostgresIsolationTrait;

    private const FILE = '2026_12_19_000001_RzCli';

    private const NEXT = '2026_12_19_000002_RzCliNext';

    protected function setUp(): void
    {
        $this->installPhar();
        $this->openIsolated();
    }

    protected function tearDown(): void
    {
        $this->closeIsolated();
        parent::tearDown();
    }

    /** Reviewer reproduction (M1): SELECT on the ledger, no USAGE on its schema, one applied row, one drifted file. */
    public function testStatusAsARoleThatMayNotUseTheLedgerSchemaExitsOneWithAndWithoutCheck(): void
    {
        $this->site($this->connection());
        $this->assertSame(0, $this->cli('rz_demo/cli')[0]);
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON ALL TABLES IN SCHEMA public TO {$role}");
        $this->pdo()->exec('REVOKE ALL ON SCHEMA public FROM PUBLIC');
        \file_put_contents($this->migrationPath(self::FILE), "\n// drift\n", \FILE_APPEND);
        $this->site($this->connection($role), keepMigrations: true);

        foreach ([['--status'], ['--status', '--check']] as $args) {
            [$code, $out] = $this->cli(...$args);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('[FAIL] status read failed', $out);
            $this->assertStringContainsString('(no USAGE)', $out);
            $this->assertStringNotContainsString('pending=', $out, 'a privilege problem is never shown as a pending ledger');
        }

        $this->site($this->connection(), keepMigrations: true);
        [$code, $out] = $this->cli('--status', '--check');
        $this->assertSame([1, true], [$code, \str_contains($out, '[DRIFT]')], 'owner: ' . $out);

        $this->pdo()->exec("GRANT USAGE ON SCHEMA public TO {$role}");
        $this->site($this->connection($role), keepMigrations: true);
        [$code, $out] = $this->cli('--status', '--check');
        $this->assertSame([1, true], [$code, \str_contains($out, '[DRIFT]')], 'read-only role: ' . $out);
    }

    public function testCheckWithoutStatusOnAFreshDatabaseWritesNothing(): void
    {
        $this->site($this->connection());
        $before = $this->catalogFingerprint();

        foreach ([['rz_demo/cli', '--check'], ['--check']] as $args) {
            [$code, $out] = $this->cli(...$args);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('--check requires --status; nothing was applied or written', $out);
        }

        $this->assertSame($before, $this->catalogFingerprint(), 'a table, index or sequence was created');
        $this->assertSame([], $this->userTables());
        $this->assertFileDoesNotExist($this->marker(self::FILE), 'a migration file ran');

        $this->assertSame(0, $this->cli('rz_demo/cli')[0], 'a normal migrate still works');
        $this->assertFileExists($this->marker(self::FILE));
        $this->assertSame(['razy_migration_meta', 'razy_migrations', 'rz_cli_a'], $this->userTables());
    }

    public function testCheckWithoutStatusOnALedgerWithAPendingFileWritesNothing(): void
    {
        $this->site($this->connection());
        $this->assertSame(0, $this->cli('rz_demo/cli')[0]);
        $this->migration(self::NEXT, 'CREATE TABLE rz_cli_b (id integer PRIMARY KEY)');
        $before = $this->catalogFingerprint('razy_migrations', 'razy_migration_meta');

        [$code, $out] = $this->cli('rz_demo/cli', '--check');

        $this->assertSame(1, $code, $out);
        $this->assertSame($before, $this->catalogFingerprint('razy_migrations', 'razy_migration_meta'), 'the ledger or the catalog changed');
        $this->assertFileDoesNotExist($this->marker(self::NEXT), 'the pending file ran');

        [$code, $out] = $this->cli('rz_demo/cli');
        $this->assertSame(0, $code, $out);
        $this->assertFileExists($this->marker(self::NEXT));
        $this->assertContains('rz_cli_b', $this->userTables());
    }

    /**
     * Reviewer r3 F1: PGOPTIONS stores search_path verbatim, so an unquoted `$USER` reaches the role's own schema (the
     * server lower-cases it first). The ledger there, which the role may not use, is a read failure (exit 1), not
     * "every file pending" (exit 0, or 2 with --check).
     */
    public function testAnUnquotedUpperCaseUserEntryFromPgoptionsIsAReadFailure(): void
    {
        $role = $this->createRole();
        $this->pdo()->exec("CREATE SCHEMA {$role}");
        $this->site($this->connection());
        $this->assertSame(0, $this->cliWith(['PGOPTIONS' => "-c search_path={$role}"], 'rz_demo/cli')[0]);
        $this->pdo()->exec("GRANT SELECT ON ALL TABLES IN SCHEMA {$role} TO {$role}");
        \file_put_contents($this->migrationPath(self::FILE), "\n// drift\n", \FILE_APPEND);
        $this->site($this->connection($role), keepMigrations: true);
        $env = ['PGOPTIONS' => '-c search_path=$USER,public'];

        foreach ([['--status'], ['--status', '--check']] as $args) {
            [$code, $out] = $this->cliWith($env, ...$args);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString("[FAIL] status read failed: Migration status cannot read table 'razy_migrations': it exists in schema '{$role}'", $out);
            $this->assertStringNotContainsString('pending=', $out);
        }

        $this->pdo()->exec("GRANT USAGE ON SCHEMA {$role} TO {$role}");
        [$code, $out] = $this->cliWith($env, '--status', '--check');
        $this->assertSame([1, true], [$code, \str_contains($out, '[DRIFT]')], 'with USAGE the server resolves $USER to that schema: ' . $out);
    }

    /** Upgrade rule (CHANGELOG): adding `atomic` needs the ledger owner; a non-owner fails closed before any file. */
    public function testANonOwnerFirstMigrateOnAnOldLedgerFailsBeforeAnyFile(): void
    {
        $this->site($this->connection());
        $this->assertSame(0, $this->cli('rz_demo/cli')[0]);
        $this->pdo()->exec('ALTER TABLE razy_migrations DROP COLUMN atomic');
        $this->migration(self::NEXT, 'CREATE TABLE rz_cli_b (id integer PRIMARY KEY)');
        $role = $this->createRole();
        $this->pdo()->exec("GRANT USAGE, CREATE ON SCHEMA public TO {$role}");
        $this->pdo()->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON razy_migrations, razy_migration_meta TO {$role}");
        $this->pdo()->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");
        $before = $this->catalogFingerprint('razy_migrations', 'razy_migration_meta');
        $this->site($this->connection($role), keepMigrations: true);

        [$code, $out] = $this->cli('rz_demo/cli');

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('must be owner of table razy_migrations', $out);
        $this->assertFileDoesNotExist($this->marker(self::NEXT), 'a migration file ran');
        $this->assertSame($before, $this->catalogFingerprint('razy_migrations', 'razy_migration_meta'));

        $this->site($this->connection(), keepMigrations: true);
        $this->assertSame(0, $this->cli('rz_demo/cli')[0], 'the first migrate as the owner, once');
        $this->site($this->connection($role), keepMigrations: true);
        $this->migration('2026_12_19_000003_RzCliLast', 'CREATE TABLE rz_cli_c (id integer PRIMARY KEY)');
        [$code, $out] = $this->cli('rz_demo/cli');
        $this->assertSame(0, $code, 'after that the non-owner migrates: ' . $out);
        $this->assertContains('rz_cli_c', $this->userTables());
    }

    // ── Helpers ──────────────────────────────────────────────────────

    /** @param array<string, int|string> $connection */
    private function site(array $connection, bool $keepMigrations = false): void
    {
        $module = $this->root . '/sites/rz_demo/rz_demo/cli';
        @\mkdir($module . '/default/migration', 0o700, true);
        @\mkdir($module . '/default/controller', 0o700, true);
        @\mkdir($this->root . '/config/rz_demo', 0o700, true);
        \file_put_contents($this->root . '/sites/rz_demo/dist.php', "<?php\nreturn ['dist' => 'rz_demo', 'global_module' => false, "
            . "'autoload_shared' => false, 'greedy' => true, 'strict' => false, 'fallback' => true, 'modules' => ['*' => ['rz_demo/cli' => 'default']]];\n");
        \file_put_contents($module . '/module.php', "<?php\nreturn ['module_code' => 'rz_demo/cli', 'name' => 'cli', 'author' => 'demo', "
            . "'description' => 'demo', 'version' => '0.0.1'];\n");
        \file_put_contents($module . '/default/package.php', "<?php\nreturn ['name' => 'cli', 'version' => '0.0.1', 'author' => 'demo', "
            . "'description' => 'demo', 'api_name' => 'rz_demo_cli'];\n");
        \file_put_contents($module . '/default/controller/cli.php', "<?php\nnamespace Razy\\Module\\rz_demo_cli;\nuse Razy\\Agent;\nuse Razy\\Controller;\n"
            . "return new class () extends Controller { public function __onLoad(Agent \$agent): bool { return true; } };\n");
        \file_put_contents($this->root . '/config/rz_demo/cli.php', '<?php return ' . \var_export(['database' => ['type' => 'pgsql', 'connection' => $connection]], true) . ';');
        \chmod($this->root . '/config/rz_demo/cli.php', 0o600);
        if (!$keepMigrations) {
            $this->migration(self::FILE, 'CREATE TABLE rz_cli_a (id integer PRIMARY KEY)');
        }
    }

    /** A migration that leaves a marker file when it runs, so "no file executed" is observable outside the database. */
    private function migration(string $name, string $sql): void
    {
        \file_put_contents($this->migrationPath($name), "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . '    public function up(\Razy\Database\SchemaBuilder $schema): void { file_put_contents(' . \var_export($this->marker($name), true)
            . ", 'ran'); \$schema->raw(" . \var_export($sql, true) . "); }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void { }\n};\n");
    }

    private function migrationPath(string $name): string
    {
        return $this->root . "/sites/rz_demo/rz_demo/cli/default/migration/{$name}.php";
    }

    private function marker(string $name): string
    {
        return $this->root . "/ran-{$name}";
    }

    /**
     * @return array{int, string}
     */
    private function cli(string ...$args): array
    {
        return $this->cliWith([], ...$args);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string}
     */
    private function cliWith(array $env, string ...$args): array
    {
        [$code, $out] = self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'migrate', 'rz_demo', ...$args], $this->root, $env);

        return [$code, (string) \preg_replace('/\e\[[0-9;]*m/', '', $out)];
    }
}
