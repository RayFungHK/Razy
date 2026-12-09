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
