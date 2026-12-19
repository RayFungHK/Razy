<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * RZ-G1 status (PR 1) through the real `migrate` CLI: a phar built from this
 * checkout's src/ (PharInstallTrait), one module on a SQLite file, so no
 * server is needed. Pins the exit codes of `migrate <dist> --status [--check]`
 * (proposal §7, PR 1 column), the dropped `[OK]` line in status mode, the
 * read-only status run and the unchanged apply path.
 */
#[CoversNothing]
class MigrateStatusCliTest extends TestCase
{
    use PharInstallTrait;

    private const FILE = '2026_12_19_000001_RzCli';

    private const NEXT = '2026_12_19_000002_RzCliNext';

    public function testPlainStatusWithAPendingFileExitsZeroCreatesNothingAndPrintsNoOkLine(): void
    {
        $this->site();

        [$code, $out] = $this->cli('--status');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('pending=1', $out);
        $this->assertStringNotContainsString('[OK]', $out);
        $this->assertSame([], $this->tables(), 'a status run created a table');
    }

    public function testCheckWithAPendingFileExitsExactlyTwo(): void
    {
        $this->site();

        [$code, $out] = $this->cli('--status', '--check');

        $this->assertSame(2, $code, $out);
        $this->assertStringContainsString('[PENDING] 1 file(s) pending', $out);
        $this->assertStringNotContainsString('[OK]', $out);
    }

    public function testApplyIsUnchangedAndAfterItBothStatusModesExitZero(): void
    {
        $this->site();

        [$code, $out] = $this->cli('rz_demo/cli');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[OK] Migration pass complete.', $out, 'the apply path keeps its [OK] line');
        $this->assertSame([null], $this->pdo()->query('SELECT atomic FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));

        $this->assertSame(0, $this->cli('--status')[0]);
        [$code, $out] = $this->cli('--status', '--check');
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('[OK]', $out);
    }

    public function testDriftWithAPendingFileExitsOneWithAndWithoutCheck(): void
    {
        $this->site();
        $this->assertSame(0, $this->cli('rz_demo/cli')[0]);
        $this->migration(self::FILE, 'CREATE TABLE rz_cli_a (id INTEGER PRIMARY KEY, extra INTEGER)');
        $this->migration(self::NEXT, 'CREATE TABLE rz_cli_b (id INTEGER PRIMARY KEY)');

        [$code, $out] = $this->cli('--status');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[DRIFT]', $out);
        $this->assertSame(1, $this->cli('--status', '--check')[0], 'drift has priority over the pending exit 2');
    }

    public function testAFailedStatusReadIsFailAndExitsOneNeverPending(): void
    {
        $this->site();
        // A ledger the status SELECT cannot read: the catalog answers, the query fails.
        $this->pdo()->exec('CREATE TABLE razy_migrations (id INTEGER PRIMARY KEY, migration TEXT, scope TEXT, checksum TEXT)');

        [$code, $out] = $this->cli('--status');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[FAIL] status read failed', $out);
        $this->assertStringNotContainsString('pending=', $out, 'a failed read is never shown as pending files');
        $this->assertSame(1, $this->cli('--status', '--check')[0]);
    }

    public function testAnUndeclaredModuleDatabaseStillExitsOne(): void
    {
        $this->site(declareDatabase: false);

        [$code, $out] = $this->cli('--status', '--check');

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('no config-connect database declared', $out);
    }

    public function testCheckWithoutStatusIsRefused(): void
    {
        $this->site();

        [$code, $out] = $this->cli('rz_demo/cli', '--check');

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--check requires --status; nothing was applied or written', $out);
        $this->assertSame([], $this->tables(), 'nothing was applied');
    }

    /** The refusal comes before the distributor loads: the module's __onLoad never ran, and no distributor is even looked up. */
    public function testCheckWithoutStatusIsRefusedBeforeTheDistributorLoads(): void
    {
        $this->site();
        [$code, $out] = self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'migrate', 'rz_nosuch', '--check'], $this->root);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--check requires --status', $out);
        $this->assertStringNotContainsString('Distributor folder not found', $out);

        $this->assertSame(1, $this->cli('rz_demo/cli', '--check')[0]);
        $this->assertFileDoesNotExist($this->root . '/loaded', 'the distributor loaded the module');

        $this->assertSame(0, $this->cli('--status')[0]);
        $this->assertFileExists($this->root . '/loaded', 'a status run does load the module (the probe works)');
    }

    public function testTheUsageTextSaysCheckRequiresStatusAndWritesNothingWithoutIt(): void
    {
        [$code, $out] = self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'migrate'], $this->root);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('--check', $out);
        $this->assertStringContainsString('Requires --status', $out);
        $this->assertStringContainsString('(without --status: exit 1, nothing is written)', $out);
        $this->assertStringContainsString('PostgreSQL upgrade: run the first locked run (migrate, or rollback) as the ledger owner, once;', $out);
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function site(bool $declareDatabase = true): void
    {
        $module = $this->root . '/sites/rz_demo/rz_demo/cli';
        @\mkdir($module . '/default/migration', 0o777, true);
        @\mkdir($module . '/default/controller', 0o777, true);
        @\mkdir($this->root . '/config/rz_demo', 0o777, true);
        \file_put_contents($this->root . '/sites/rz_demo/dist.php', "<?php\nreturn ['dist' => 'rz_demo', 'global_module' => false, "
            . "'autoload_shared' => false, 'greedy' => true, 'strict' => false, 'fallback' => true, 'modules' => ['*' => ['rz_demo/cli' => 'default']]];\n");
        \file_put_contents($module . '/module.php', "<?php\nreturn ['module_code' => 'rz_demo/cli', 'name' => 'cli', 'author' => 'demo', "
            . "'description' => 'demo', 'version' => '0.0.1'];\n");
        \file_put_contents($module . '/default/package.php', "<?php\nreturn ['name' => 'cli', 'version' => '0.0.1', 'author' => 'demo', "
            . "'description' => 'demo', 'api_name' => 'rz_demo_cli'];\n");
        \file_put_contents($module . '/default/controller/cli.php', "<?php\nnamespace Razy\\Module\\rz_demo_cli;\nuse Razy\\Agent;\nuse Razy\\Controller;\n"
            . 'return new class () extends Controller { public function __onLoad(Agent $agent): bool { file_put_contents('
            . \var_export($this->root . '/loaded', true) . ", 'x', FILE_APPEND); return true; } };\n");
        $config = $declareDatabase ? ['database' => ['type' => 'sqlite', 'connection' => ['database' => $this->root . '/cli.sqlite']]] : [];
        \file_put_contents($this->root . '/config/rz_demo/cli.php', '<?php return ' . \var_export($config, true) . ';');
        $this->migration(self::FILE, 'CREATE TABLE rz_cli_a (id INTEGER PRIMARY KEY)');
    }

    private function migration(string $name, string $sql): void
    {
        \file_put_contents($this->root . "/sites/rz_demo/rz_demo/cli/default/migration/{$name}.php", "<?php\n"
            . "return new class extends \\Razy\\Database\\Migration {\n"
            . '    public function up(\Razy\Database\SchemaBuilder $schema): void { $schema->raw(' . \var_export($sql, true) . "); }\n"
            . "    public function down(\\Razy\\Database\\SchemaBuilder \$schema): void { }\n};\n");
    }

    /**
     * @return array{int, string}
     */
    private function cli(string ...$args): array
    {
        [$code, $out] = self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'migrate', 'rz_demo', ...$args], $this->root);

        return [$code, (string) \preg_replace('/\e\[[0-9;]*m/', '', $out)];
    }

    private function pdo(): PDO
    {
        return new PDO('sqlite:' . $this->root . '/cli.sqlite');
    }

    /** @return list<string> */
    private function tables(): array
    {
        if (!\is_file($this->root . '/cli.sqlite')) {
            return [];
        }

        return $this->pdo()->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    }
}
