<?php

/**
 * The worker request loop of main.php, run for real (PharInstallTrait).
 *
 * Each case checks the status of every request and how often the app booted
 * (`__onInit`) and became ready (`__onReady`). An XHR answer, a redirect and a
 * 404 leave the route by exception. However the route ends, the finished boot
 * is reused; a boot that did not finish never is.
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
final class WorkerRequestLoopTest extends TestCase
{
    use PharInstallTrait;

    /** `__onReady` fails as often as the file `fail` says. */
    private const CONTROLLER = <<<'PHP'
        <?php
        use Razy\Agent;
        use Razy\Controller;

        return new class() extends Controller {
            public function __onInit(Agent $agent): bool
            {
                file_put_contents(SYSTEM_ROOT . '/log', "boot\n", FILE_APPEND);
                foreach (['plain', 'json', 'throws'] as $name) {
                    $agent->addRoute('/' . $name, $name);
                }

                return true;
            }

            public function __onReady(): void
            {
                $left = (int) @file_get_contents(SYSTEM_ROOT . '/fail');
                if ($left > 0) {
                    file_put_contents(SYSTEM_ROOT . '/fail', (string) ($left - 1));
                    throw new RuntimeException('not ready');
                }
                file_put_contents(SYSTEM_ROOT . '/log', "ready\n", FILE_APPEND);
            }
        };
        PHP;

    private const HANDLERS = [
        'plain' => "echo 'plain';",
        'json' => "file_put_contents(SYSTEM_ROOT . '/log', \"json\\n\", FILE_APPEND); \$this->xhr()->data(['ok' => true])->send();",
        'throws' => "throw new RuntimeException('route failed');",
    ];

    /**
     * @return array<string, array{list<string>, list<int>}> paths, statuses
     */
    public static function multisiteSequences(): array
    {
        return [
            'plain, then XHR' => [['/plain', '/json', '/json', '/plain'], [200, 200, 200, 200]],
            'XHR only' => [['/json', '/json', '/json', '/json'], [200, 200, 200, 200]],
            'not found' => [['/none', '/none', '/plain', '/none'], [404, 404, 200, 404]],
            'a route that fails' => [['/throws', '/throws', '/plain', '/json'], [500, 500, 200, 200]],
        ];
    }

    /**
     * @param list<string> $paths
     * @param list<int> $statuses
     */
    #[DataProvider('multisiteSequences')]
    public function testAMultisiteWorkerReusesItsBootHoweverTheRouteEnded(array $paths, array $statuses): void
    {
        $this->installDist(self::CONTROLLER, self::HANDLERS);

        self::assertSame($statuses, $this->serve($paths));
        // Two boots: the first request builds its own distributor, the second builds the cached one.
        self::assertSame(['boot' => 2, 'ready' => 2, 'json' => \count(\array_keys($paths, '/json', true))], $this->logged('boot', 'ready', 'json'));
    }

    public function testAMultisiteBootThatFailedIsNeverReused(): void
    {
        $this->installDist(self::CONTROLLER, self::HANDLERS);
        \file_put_contents($this->root . '/fail', '3');

        // Three failed boots, each tried afresh; the fourth finishes and serves the rest.
        self::assertSame([500, 500, 500, 200, 200, 200], $this->serve(['/json', '/json', '/plain', '/json', '/json', '/plain']));
        self::assertSame(['boot' => 4, 'ready' => 1, 'json' => 2], $this->logged('boot', 'ready', 'json'));
    }

    public function testASetupRequestDoesNotStandInForTheBoot(): void
    {
        $this->installDist(self::CONTROLLER, self::HANDLERS);

        // The setup door answers before the lifecycle runs, so its distributor is not a booted one.
        $statuses = $this->serve(['/plain', '/__setup/acme/hello', '/plain', '/json']);
        self::assertSame([200, 200, 200], [$statuses[0], $statuses[2], $statuses[3]]);
        self::assertSame(['boot' => 3, 'ready' => 2, 'json' => 1], $this->logged('boot', 'ready', 'json'));
    }

    public function testAStandaloneWorkerBootsOnceHoweverTheRouteEnded(): void
    {
        $this->installStandalone(self::CONTROLLER, self::HANDLERS);

        self::assertSame([200, 404, 500, 200, 200], $this->serve(['/json', '/none', '/throws', '/json', '/plain']));
        self::assertSame(['boot' => 1, 'ready' => 1, 'json' => 2], $this->logged('boot', 'ready', 'json'));
    }

    public function testAStandaloneBootThatFailedIsRunAgain(): void
    {
        $this->installStandalone(self::CONTROLLER, self::HANDLERS);
        \file_put_contents($this->root . '/fail', '2');

        self::assertSame([500, 500, 200, 200], $this->serve(['/json', '/plain', '/json', '/plain']));
        self::assertSame(['boot' => 3, 'ready' => 1, 'json' => 1], $this->logged('boot', 'ready', 'json'));
    }
}
