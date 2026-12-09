<?php

/**
 * Module middleware under a compiled boot: it runs, or the compile is refused.
 *
 * A compiled boot does not re-run `__onInit`. A middleware registered there is
 * replayed as `new $class()`; one that cannot be rebuilt that way must refuse
 * `php Razy.phar compile`, or the module's routes would serve without it.
 * `__onLoad` runs on every boot, so any middleware may be registered there.
 *
 * Each case runs the real CLI and then serves a gated route (PharInstallTrait):
 * `/shut` is refused with 403 by the gate, `/open` is let through.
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
final class CompiledMiddlewareTest extends TestCase
{
    use PharInstallTrait;

    private const CONTROLLER = <<<'PHP'
        <?php
        use Razy\Agent;
        use Razy\Contract\MiddlewareInterface;
        use Razy\Controller;

        if (!class_exists('PlainGate', false)) {
            class PlainGate implements MiddlewareInterface
            {
                public function handle(array $context, Closure $next): mixed
                {
                    file_put_contents(SYSTEM_ROOT . '/log', "gate\n", FILE_APPEND);
                    if ('/open' === $_SERVER['REQUEST_URI']) {
                        return $next($context);
                    }
                    Razy\Http\Headers::status(403);

                    return null;
                }
            }
            class ArgumentGate extends PlainGate
            {
                public function __construct(private string $realm)
                {
                }
            }
            class OptionGate extends PlainGate
            {
                public function __construct(private bool $strict = false)
                {
                }

                public function strict(): static
                {
                    $this->strict = true;

                    return $this;
                }

                public function handle(array $context, Closure $next): mixed
                {
                    return $this->strict ? parent::handle($context, $next) : $next($context);
                }
            }
            class SerializeGate extends OptionGate
            {
                public function __serialize(): array
                {
                    return [];
                }
            }
            class SleepGate extends OptionGate
            {
                public function __sleep(): array
                {
                    return [];
                }
            }
            class SerializableGate extends OptionGate implements \Serializable
            {
                public function serialize(): string
                {
                    return '';
                }

                public function unserialize(string $data): void
                {
                }
            }
        }

        return new class() extends Controller {
            public function __onInit(Agent $agent): bool
            {
                file_put_contents(SYSTEM_ROOT . '/log', "init\n", FILE_APPEND);
                $agent->addRoute('/shut', 'page');
                $agent->addRoute('/open', 'page');
                /* __onInit */

                return true;
            }

            public function __onLoad(Agent $agent): bool
            {
                /* __onLoad */

                return true;
            }
        };
        PHP;

    private const HANDLERS = ['page' => "file_put_contents(SYSTEM_ROOT . '/log', \"page\\n\", FILE_APPEND);"];

    private const CLOSURE = '(new PlainGate())->handle(...)';

    /**
     * @return array<string, array{bool, string, string}> standalone?, middleware, refusal
     */
    public static function notReplayable(): array
    {
        $rows = [];
        foreach (['dist' => false, 'standalone' => true] as $kind => $standalone) {
            $rows["{$kind}: closure"] = [$standalone, self::CLOSURE, 'closure module middleware'];
            $rows["{$kind}: constructor arguments"] = [$standalone, "new ArgumentGate('x')", 'middleware ArgumentGate requires constructor arguments'];
            $rows["{$kind}: one of several"] = [$standalone, 'new PlainGate(), ' . self::CLOSURE, 'closure module middleware'];
            $rows["{$kind}: optional constructor argument"] = [$standalone, 'new OptionGate(strict: true)', 'middleware OptionGate carries state'];
            $rows["{$kind}: state hidden by __serialize"] = [$standalone, 'new SerializeGate(strict: true)', 'middleware SerializeGate carries state'];
            $rows["{$kind}: state hidden by __sleep"] = [$standalone, 'new SleepGate(strict: true)', 'middleware SleepGate carries state'];
            $rows["{$kind}: state hidden by Serializable"] = [$standalone, 'new SerializableGate(strict: true)', 'middleware SerializableGate carries state'];
            $rows["{$kind}: configured after construction"] = [$standalone, '(new OptionGate())->strict()', 'middleware OptionGate carries state'];
        }

        return $rows;
    }

    /**
     * @return array<string, array{bool, string, string}> standalone?, hook, middleware
     */
    public static function compilable(): array
    {
        $rows = [];
        foreach (['dist' => false, 'standalone' => true] as $kind => $standalone) {
            $rows["{$kind}: plain class in __onInit"] = [$standalone, '__onInit', 'new PlainGate()'];
            $rows["{$kind}: plain class in __onLoad"] = [$standalone, '__onLoad', 'new PlainGate()'];
            $rows["{$kind}: closure in __onLoad"] = [$standalone, '__onLoad', self::CLOSURE];
            $rows["{$kind}: constructor arguments in __onLoad"] = [$standalone, '__onLoad', "new ArgumentGate('x')"];
            $rows["{$kind}: optional constructor argument in __onLoad"] = [$standalone, '__onLoad', 'new OptionGate(strict: true)'];
        }

        return $rows;
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function kinds(): array
    {
        return ['dist' => [false], 'standalone' => [true]];
    }

    /**
     * The other registrations no artifact can carry. A resolver and an identity are gates too.
     *
     * @return array<string, array{string, string, int}> Agent call, the call's name, status of /shut
     */
    public static function closureRegistrations(): array
    {
        $shut = "'/shut' === \$_SERVER['REQUEST_URI']";

        return [
            'resolveRequest' => ["\$agent->resolveRequest(fn (\$request) => {$shut} ? new Razy\\Http\\Response(403, 'no') : null);", 'resolveRequest', 403],
            'identity' => ['$agent->identity(fn (array $context) => null);', 'identity', 401],
            'addAuthzAbility' => ["\$agent->addAuthzAbility('other', fn (array \$context): bool => true);", 'addAuthzAbility', 200],
            'onAuthzDenied' => ['$agent->onAuthzDenied(function ($refusal): void {});', 'onAuthzDenied', 200],
            'addHealthCheck' => ["\$agent->addHealthCheck('db', fn (): bool => true);", 'addHealthCheck', 200],
        ];
    }

    #[DataProvider('notReplayable')]
    public function testMiddlewareInOnInitThatCannotBeReplayedRefusesTheCompile(bool $standalone, string $middleware, string $refusal): void
    {
        $this->install($standalone, '__onInit', $middleware);

        [$code, $output] = $this->compile($standalone);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('[REFUSED]', $output);
        self::assertStringContainsString($refusal, $output);
        self::assertStringContainsString('__onLoad', $output, 'the refusal names the way out');
        self::assertSame([], $this->artifacts());
        $this->assertGated(compiled: false, gates: \substr_count($middleware, 'Gate('));
    }

    #[DataProvider('compilable')]
    public function testMiddlewareOfACompiledBootRunsOncePerRequest(bool $standalone, string $hook, string $middleware): void
    {
        $this->install($standalone, $hook, $middleware);

        // twice: the second compile starts with a usable artifact in place
        foreach ([1, 2] as $run) {
            [$code, $output] = $this->compile($standalone);
            self::assertSame(0, $code, "compile {$run}: {$output}");
        }
        self::assertCount(1, $this->artifacts());
        $this->assertGated(compiled: true);
    }

    #[DataProvider('kinds')]
    public function testARefusedCompileLeavesNoOlderArtifactInUse(bool $standalone): void
    {
        $this->install($standalone, '__onLoad', self::CLOSURE);
        self::assertSame(0, $this->compile($standalone)[0]);
        $this->install($standalone, '__onInit', self::CLOSURE);

        // With trust declared the fingerprint is not checked, so nothing else would retire the artifact.
        [$code, $output] = $this->compile($standalone, ['RAZY_COMPILE_TRUST' => '1']);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('closure module middleware', $output);
        self::assertSame([], $this->artifacts());
    }

    public function testARecompileRetiresTheArtifactOfADistNamedOtherThanItsFolder(): void
    {
        $config = ['dist' => 'other', 'compiled_boot' => true];
        $this->installDist(\str_replace('/* __onLoad */', '$agent->middleware(' . self::CLOSURE . ');', self::CONTROLLER), self::HANDLERS, $config);
        self::assertSame(0, $this->compile(false)[0]);
        self::assertSame(['other@_.php'], \array_map(\basename(...), $this->artifacts()));
        $this->installDist(\str_replace('/* __onInit */', '$agent->middleware(' . self::CLOSURE . ');', self::CONTROLLER), self::HANDLERS, $config);

        [$code, $output] = $this->compile(false, ['RAZY_COMPILE_TRUST' => '1']);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('closure module middleware', $output);
        self::assertSame([], $this->artifacts());
    }

    public function testACompileWhoseDistConfigThrowsLeavesNoOlderArtifactInUse(): void
    {
        $this->install(false, '__onLoad', self::CLOSURE);
        self::assertSame(0, $this->compile(false)[0]);
        \file_put_contents($this->root . '/sites/demo/dist.php', "<?php throw new RuntimeException('no setting');");

        [$code, $output] = $this->compile(false, ['RAZY_COMPILE_TRUST' => '1']);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('no setting', $output);
        self::assertSame([], $this->artifacts());
    }

    #[DataProvider('closureRegistrations')]
    public function testAClosureRegistrationInOnInitRefusesTheCompile(string $call, string $name, int $shut): void
    {
        $this->installCalls('__onInit', $call);

        [$code, $output] = $this->compile(false);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString("acme/hello: {$name}() in __onInit", $output);
        self::assertSame([], $this->artifacts());
        self::assertSame([$shut, 200], $this->serve(['/shut', '/open']), 'the full boot keeps the gate');
    }

    #[DataProvider('closureRegistrations')]
    public function testAClosureRegistrationInOnLoadHoldsUnderACompiledBoot(string $call, string $name, int $shut): void
    {
        $this->installCalls('__onLoad', $call);

        [$code, $output] = $this->compile(false);

        self::assertSame(0, $code, $output);
        @\unlink($this->root . '/log');
        self::assertSame([$shut, 200], $this->serve(['/shut', '/open']));
        self::assertSame(0, $this->logged('init')['init'], 'the boot was the compiled one');
    }

    /** `/shut` asks for the ability `member`, which every signed-in user has; `/open` asks for nothing. */
    private function installCalls(string $hook, string $call): void
    {
        $routes = "\$agent->addRoute('/shut', (new Razy\\Route('page'))->can('member'));";
        $controller = \str_replace("\$agent->addRoute('/shut', 'page');", $routes, self::CONTROLLER);
        $controller = \str_replace('/* __onLoad */', "\$agent->addAuthzAbility('member', fn (array \$context): bool => true); /* __onLoad */", $controller);
        $this->installDist(\str_replace("/* {$hook} */", $call, $controller), self::HANDLERS, ['compiled_boot' => true]);
    }

    private function install(bool $standalone, string $hook, string $middleware): void
    {
        $controller = \str_replace("/* {$hook} */", "\$agent->middleware({$middleware});", self::CONTROLLER);
        $standalone ? $this->installStandalone($controller, self::HANDLERS) : $this->installDist($controller, self::HANDLERS, ['compiled_boot' => true]);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string}
     */
    private function compile(bool $standalone, array $env = []): array
    {
        return self::execute([\PHP_BINARY, $this->root . '/Razy.phar', 'compile', $standalone ? '--standalone=' . $this->root . '/standalone' : 'demo'], $this->root, $env);
    }

    /**
     * @return list<string>
     */
    private function artifacts(): array
    {
        return \glob($this->root . '/data/compiled/*.php') ?: [];
    }

    /** Each gate runs once per request until one refuses it; `__onInit` is skipped exactly when the boot is compiled. */
    private function assertGated(bool $compiled, int $gates = 1): void
    {
        @\unlink($this->root . '/log');

        self::assertSame([403, 200, 403], $this->serve(['/shut', '/open', '/shut']));
        $logged = $this->logged('gate', 'page', 'init');
        self::assertSame([2 + $gates, 1], [$logged['gate'], $logged['page']]);
        self::assertSame($compiled, 0 === $logged['init']);
    }
}
