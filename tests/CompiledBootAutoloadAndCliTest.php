<?php

/**
 * RZ-COMPILED-BOOT-AUTOLOAD: compiled boot module library autoloading,
 * CLI script route replay, and non-zero exit codes from `php Razy.phar run`.
 *
 * Every test compiles and runs in fresh child `php` processes against a phar
 * built from this checkout's `src/` (PharInstallTrait), so PHP's class table
 * starts empty just as it does under FPM, worker boot, and CLI cron runs.
 *
 * This file is part of Razy.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class CompiledBootAutoloadAndCliTest extends TestCase
{
    use PharInstallTrait;

    /**
     * @return array<string, array{bool}>
     */
    public static function bootModes(): array
    {
        return [
            'uncompiled' => [false],
            'compiled' => [true],
        ];
    }

    public function testCompiledDistAutoloadsModuleLibraryClassesInterfacesAndTraitsForHttp200(): void
    {
        $this->installLibraryDist(compiled: true, withConsumer: true);

        [$compileCode, $compileOut] = $this->compileDist();
        self::assertSame(0, $compileCode, $compileOut);
        self::assertCount(1, \glob($this->root . '/data/compiled/*.php') ?: []);

        @\unlink($this->root . '/log');

        // Fresh worker process: PHP starts with none of the module library/ types loaded.
        $statuses = $this->serve(['/greet', '/consumer']);
        self::assertSame([200, 200], $statuses);

        $logged = $this->logged('init', 'consumer-init', 'greet:ok:nested', 'consumer:ok:nested');
        self::assertSame(0, $logged['init'], 'compiled boot skips __onInit');
        self::assertSame(0, $logged['consumer-init'], 'compiled boot skips dependent __onInit');
        self::assertSame(1, $logged['greet:ok:nested'], 'controller and route used library/ class, interface, trait and nested helper');
        self::assertSame(1, $logged['consumer:ok:nested'], 'dependent module controller autoloaded dependency library/ class');
    }

    public function testCompiledStandaloneAutoloadsLibraryInterfaceAndClassForHttp200(): void
    {
        $controller = <<<'PHP'
            <?php
            use Razy\Agent;
            use Razy\Controller;
            use standalone\app\AppContract;
            use standalone\app\AppHelper;

            return new class() extends Controller implements AppContract {
                public function __onInit(Agent $agent): bool
                {
                    file_put_contents(SYSTEM_ROOT . '/log', "sa-init\n", FILE_APPEND);
                    $agent->addRoute('/ping', 'ping');

                    return true;
                }

                public function label(): string
                {
                    return AppHelper::tag();
                }
            };
            PHP;
        $this->installStandalone($controller, [
            'ping' => "file_put_contents(SYSTEM_ROOT . '/log', 'sa:' . \$this->label() . \"\\n\", FILE_APPEND);",
        ]);

        $libDir = $this->root . '/standalone/library';
        \mkdir($libDir, 0o777, true);
        \file_put_contents($libDir . '/AppContract.php', "<?php\nnamespace standalone\\app;\ninterface AppContract { public function label(): string; }\n");
        \file_put_contents($libDir . '/AppHelper.php', "<?php\nnamespace standalone\\app;\nclass AppHelper { public static function tag(): string { return 'ready'; } }\n");

        [$code, $out] = self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'compile', '--standalone=' . $this->root . '/standalone'], $this->root);
        self::assertSame(0, $code, $out);

        @\unlink($this->root . '/log');
        self::assertSame([200], $this->serve(['/ping']));

        $logged = $this->logged('sa-init', 'sa:ready');
        self::assertSame(0, $logged['sa-init'], 'standalone compiled boot skips __onInit');
        self::assertSame(1, $logged['sa:ready']);
    }

    #[DataProvider('bootModes')]
    public function testCliRunExecutesMatchedModuleScriptWithLibraryAutoload(bool $compiled): void
    {
        $this->installLibraryDist(compiled: $compiled);

        if ($compiled) {
            [$compileCode, $compileOut] = $this->compileDist();
            self::assertSame(0, $compileCode, $compileOut);
        }

        @\unlink($this->root . '/log');

        [$code, $output] = $this->runCli('localhost/hello/greet-cli/world');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('CLI_OK:ok:nested:world', $output);

        $logged = $this->logged('init');
        self::assertSame($compiled ? 0 : 1, $logged['init'], $compiled ? 'compiled CLI boot skips __onInit' : 'uncompiled CLI boot runs __onInit');
    }

    #[DataProvider('bootModes')]
    public function testCliRunExitsNonZeroOnUnknownScriptRoute(bool $compiled): void
    {
        $this->installLibraryDist(compiled: $compiled, withNotFoundHandler: true);

        if ($compiled) {
            [$compileCode, $compileOut] = $this->compileDist();
            self::assertSame(0, $compileCode, $compileOut);
        }

        @\unlink($this->root . '/log');

        [$code, $output] = $this->runCli('localhost/hello/no-such-script');

        self::assertNotSame(0, $code, "unknown script route must exit non-zero; output: {$output}");
        self::assertStringContainsString('404 Not Found', $output);

        $logged = $this->logged('init');
        self::assertSame($compiled ? 0 : 1, $logged['init']);
    }

    #[DataProvider('bootModes')]
    public function testCliRunExitsNonZeroOnUncaughtBootClassLoadingError(bool $compiled): void
    {
        $this->installLibraryDist(compiled: $compiled);

        if ($compiled) {
            [$compileCode, $compileOut] = $this->compileDist();
            self::assertSame(0, $compileCode, $compileOut);
        }

        @\unlink($this->root . '/log');

        // Trigger the missing class via env so the compiled artifact fingerprint stays fresh.
        [$code, $output] = $this->runCli('localhost/hello/greet-cli', ['RAZY_TEST_MISSING_BOOT_CLASS' => '1']);

        self::assertNotSame(0, $code, "boot class-loading error must exit non-zero; output: {$output}");
        self::assertStringContainsString('MissingAtBoot', $output);
        self::assertStringContainsString('not found', $output);

        $logged = $this->logged('init');
        self::assertSame($compiled ? 0 : 1, $logged['init']);
    }

    #[DataProvider('bootModes')]
    public function testCliRunExitsNonZeroOnUncaughtScriptException(bool $compiled): void
    {
        $this->installLibraryDist(compiled: $compiled);

        if ($compiled) {
            [$compileCode, $compileOut] = $this->compileDist();
            self::assertSame(0, $compileCode, $compileOut);
        }

        [$code, $output] = $this->runCli('localhost/hello/boom-cli');

        self::assertNotSame(0, $code, "uncaught script exception must exit non-zero; output: {$output}");
        self::assertStringContainsString('script exploded', $output);
    }

    public function testCliRunExitsNonZeroOnMissingPathAndUnknownHost(): void
    {
        $this->installLibraryDist(compiled: false);

        [$emptyCode, $emptyOut] = self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'run'], $this->root);
        self::assertNotSame(0, $emptyCode, $emptyOut);

        [$hostCode, $hostOut] = $this->runCli('unknown.invalid/hello/greet-cli');
        self::assertNotSame(0, $hostCode, $hostOut);
    }

    private function installLibraryDist(bool $compiled, bool $withConsumer = false, bool $withNotFoundHandler = false): void
    {
        $notFoundHook = $withNotFoundHandler
            ? "\$agent->onNotFound(fn (\\Razy\\Http\\RequestContext \$r) => new \\Razy\\Http\\Response(404, 'custom html 404'));"
            : '';

        $controller = <<<PHP
            <?php
            use acme\\hello\\GreetingContract;
            use acme\\hello\\GreetingService;
            use acme\\hello\\GreetingTrait;
            use acme\\hello\\Sub\\NestedHelper;
            use Razy\\Agent;
            use Razy\\Controller;

            return new class() extends Controller implements GreetingContract {
                use GreetingTrait;

                private string \$status = '';

                public function __onInit(Agent \$agent): bool
                {
                    file_put_contents(SYSTEM_ROOT . '/log', "init\\n", FILE_APPEND);
                    \$agent->addRoute('/greet', 'greet');
                    \$agent->addScript([
                        'greet-cli' => 'cli/greet',
                        'boom-cli' => 'cli/boom',
                    ]);

                    return true;
                }

                public function __onLoad(Agent \$agent): bool
                {
                    if ('1' === (string) getenv('RAZY_TEST_MISSING_BOOT_CLASS')) {
                        new \\acme\\hello\\MissingAtBoot();
                    }
                    \$this->status = (new GreetingService())->status() . ':' . NestedHelper::suffix();
                    {$notFoundHook}

                    return true;
                }

                public function statusLabel(): string
                {
                    return \$this->formatStatus(\$this->status);
                }
            };
            PHP;

        $modulePins = ['acme/hello' => 'default'];
        if ($withConsumer) {
            $modulePins['acme/consumer'] = 'default';
        }

        $this->installDist(
            $controller,
            [
                'greet' => "file_put_contents(SYSTEM_ROOT . '/log', 'greet:' . \$this->statusLabel() . \"\\n\", FILE_APPEND);",
            ],
            [
                'compiled_boot' => $compiled,
                'modules' => ['*' => $modulePins],
            ],
        );

        $helloDefault = $this->root . '/sites/demo/acme/hello/default';
        $libDir = $helloDefault . '/library';
        \mkdir($libDir . '/Sub', 0o777, true);
        \file_put_contents($libDir . '/GreetingContract.php', "<?php\nnamespace acme\\hello;\ninterface GreetingContract { public function statusLabel(): string; }\n");
        \file_put_contents($libDir . '/GreetingTrait.php', "<?php\nnamespace acme\\hello;\ntrait GreetingTrait { protected function formatStatus(string \$s): string { return \$s; } }\n");
        \file_put_contents($libDir . '/GreetingService.php', "<?php\nnamespace acme\\hello;\nclass GreetingService { public function status(): string { return 'ok'; } }\n");
        \file_put_contents($libDir . '/Sub/NestedHelper.php', "<?php\nnamespace acme\\hello\\Sub;\nclass NestedHelper { public static function suffix(): string { return 'nested'; } }\n");

        $cliDir = $helloDefault . '/controller/cli';
        \mkdir($cliDir, 0o777, true);
        \file_put_contents($cliDir . '/greet.php', "<?php\nuse acme\\hello\\GreetingService;\nreturn function (string \$who = ''): void {\n    echo 'CLI_OK:' . \$this->statusLabel() . ':' . \$who . PHP_EOL;\n    (new GreetingService())->status();\n};\n");
        \file_put_contents($cliDir . '/boom.php', "<?php\nreturn function (): void {\n    throw new \\RuntimeException('script exploded');\n};\n");

        if ($withConsumer) {
            $consumerRoot = $this->root . '/sites/demo/acme/consumer';
            $consumerDefault = $consumerRoot . '/default';
            \mkdir($consumerDefault . '/controller', 0o777, true);
            \file_put_contents($consumerRoot . '/module.php', "<?php\nreturn ['module_code' => 'acme/consumer', 'author' => 'test', 'description' => 'test'];\n");
            \file_put_contents($consumerDefault . '/package.php', "<?php\nreturn ['alias' => 'consumer', 'require' => ['acme/hello' => '*']];\n");
            \file_put_contents($consumerDefault . '/controller/consumer.php', <<<'PHP'
                <?php
                use acme\hello\GreetingService;
                use acme\hello\Sub\NestedHelper;
                use Razy\Agent;
                use Razy\Controller;

                return new class() extends Controller {
                    private string $depStatus = '';

                    public function __onInit(Agent $agent): bool
                    {
                        file_put_contents(SYSTEM_ROOT . '/log', "consumer-init\n", FILE_APPEND);
                        $agent->addRoute('/consumer', 'show');

                        return true;
                    }

                    public function __onLoad(Agent $agent): bool
                    {
                        $this->depStatus = (new GreetingService())->status() . ':' . NestedHelper::suffix();

                        return true;
                    }

                    public function depStatus(): string
                    {
                        return $this->depStatus;
                    }
                };
                PHP);
            \file_put_contents($consumerDefault . '/controller/consumer.show.php', "<?php\nreturn function (): void {\n    file_put_contents(SYSTEM_ROOT . '/log', 'consumer:' . \$this->depStatus() . \"\\n\", FILE_APPEND);\n};\n");
        }
    }

    /**
     * @return array{int, string}
     */
    private function compileDist(): array
    {
        return self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'compile', 'demo'], $this->root);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string}
     */
    private function runCli(string $path, array $env = []): array
    {
        return self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'run', $path], $this->root, $env);
    }
}
