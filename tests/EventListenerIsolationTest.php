<?php

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use DivisionByZeroError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Contract\DistributorInterface;
use Razy\Controller;
use Razy\Distributor\ModuleRegistry;
use Razy\Error;
use Razy\Error\ErrorReporter;
use Razy\EventEmitter;
use Razy\Http\Headers;
use Razy\Logger;
use Razy\Module;
use Razy\Module\ClosureLoader;
use Razy\Module\EventDispatcher;
use Razy\ModuleInfo;
use Razy\RuntimeMode;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * A listener that throws must not abort the other listeners or replace the caller's
 * response when the emitter is isolated. The default (not isolated) is unchanged.
 */
#[CoversClass(EventEmitter::class)]
#[CoversClass(EventDispatcher::class)]
class EventListenerIsolationTest extends TestCase
{
    private const SOURCE = 'vendor/source';

    private ModuleRegistry $registry;

    private Module $source;

    private Logger $logger;

    private DistributorInterface $distributor;

    /** @var list<object> controllers that record their __onError calls */
    private array $controllers = [];

    protected function setUp(): void
    {
        $this->logger = new Logger(null, 'debug', 'Y-m-d', true);
        ErrorReporter::setLogger($this->logger);
        $this->registry = new ModuleRegistry(new stdClass());
        $this->distributor = $this->createMock(DistributorInterface::class);
        $this->distributor->method('getRegistry')->willReturn($this->registry);
        $this->source = $this->moduleMock(self::SOURCE, new EventDispatcher(), $this->controller(false));
    }

    protected function tearDown(): void
    {
        ErrorReporter::setLogger(null);
        Error::reset();
        RuntimeMode::simulateWeb(false);
        Headers::stopCapture();
    }

    // -- the bug, as it is today (default mode) --------------------------------

    public function testDefaultModeThrowingListenerReplacesTheCallersResponse(): void
    {
        RuntimeMode::simulateWeb(true);
        Headers::startCapture();
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        }, true);

        \ob_start();
        echo 'the callers partial response';
        $this->emitter('save')->resolve();
        $output = (string) \ob_get_clean();

        $this->assertStringNotContainsString('the callers partial response', $output, 'default __onError replaced the buffered response');
        $this->assertStringContainsString(Error::DEFAULT_HEADING, $output);
    }

    public function testDefaultModeRoutesAThrowToOnErrorOfTheListeningModule(): void
    {
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        });

        $emitter = $this->emitter('save')->resolve();

        $this->assertSame(['save'], $this->onErrorCalls());
        $this->assertSame([null], $emitter->getAllResponse());
    }

    public function testDefaultModeFailingOnErrorHookAbortsTheLaterListeners(): void
    {
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        }, false, true);
        $this->addListener('vendor/good', 'save', static fn () => 'late');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fail-closed');
        $this->emitter('save')->resolve();
    }

    // -- isolated mode ----------------------------------------------------------

    public function testIsolatedThrowingListenerReturnsNullAndLeavesTheResponseAlone(): void
    {
        RuntimeMode::simulateWeb(true);
        Headers::startCapture();
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        }, true);

        \ob_start();
        echo 'the callers partial response';
        $emitter = $this->emitter('save')->isolate()->resolve();
        $output = (string) \ob_get_clean();

        $this->assertSame('the callers partial response', $output);
        $this->assertSame([null], $emitter->getAllResponse());
        $this->assertSame([], $this->onErrorCalls(), 'the page-rendering hook is not used');
    }

    public function testIsolatedOneFailingListenerDoesNotAbortTheOthersAndKeepsOrder(): void
    {
        $this->addListener('vendor/a', 'save', static fn () => 'a');
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        });
        $this->addListener('vendor/c', 'save', static fn () => 'c');

        $seen = [];
        $emitter = $this->emitter('save', function ($result, string $code) use (&$seen): void {
            $seen[] = [$code, $result];
        })->isolate()->resolve();

        $this->assertSame(['a', null, 'c'], $emitter->getAllResponse());
        $this->assertSame([['vendor/a', 'a'], ['vendor/bad', null], ['vendor/c', 'c']], $seen);
    }

    public function testIsolatedPassesArgsAndKeepsSuccessfulReturnValues(): void
    {
        $this->addListener('vendor/a', 'save', static fn (int $x, string $y) => [$x + 1, $y]);

        $emitter = $this->emitter('save')->isolate()->resolve(41, 'z');

        $this->assertSame([[42, 'z']], $emitter->getAllResponse());
        $this->assertSame([], $emitter->getFailures());
    }

    public function testIsolatedErrorsAreCaughtToo(): void
    {
        $this->addListener('vendor/bad', 'save', static fn () => \intdiv(1, 0));
        $this->addListener('vendor/good', 'save', static fn () => 'ok');

        $emitter = $this->emitter('save')->isolate()->resolve();

        $this->assertSame([null, 'ok'], $emitter->getAllResponse());
        $this->assertInstanceOf(DivisionByZeroError::class, $emitter->getFailures()[0]['error']);
    }

    public function testIsolatedFailureIsReportedWithListenerIdentity(): void
    {
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        });

        $emitter = $this->emitter('save')->isolate()->resolve();

        $failure = $emitter->getFailures()[0];
        $this->assertSame('vendor/bad', $failure['listener']);
        $this->assertSame(self::SOURCE, $failure['source']);
        $this->assertSame('save', $failure['event']);
        $this->assertSame('listener boom', $failure['error']->getMessage());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $failure['error_id']);

        $lines = \array_column($this->logger->getBuffer(), 'message');
        $identity = \array_values(\array_filter($lines, static fn (string $m): bool => \str_contains($m, 'vendor/bad') && \str_contains($m, 'save')));
        $this->assertCount(1, $identity, 'one line names the listener module and the event');
        $this->assertStringContainsString($failure['error_id'], $identity[0]);
        $reports = \array_values(\array_filter($lines, static fn (string $m): bool => \str_contains($m, 'RuntimeException: listener boom')));
        $this->assertCount(1, $reports, 'the exception itself goes through ErrorReporter under the same id');
        $this->assertStringContainsString($failure['error_id'], $reports[0]);
    }

    public function testIsolatedNestedTriggerKeepsInnerFailureInTheInnerEmitter(): void
    {
        $this->addListener('vendor/bad', 'inner', static function (): never {
            throw new RuntimeException('inner boom');
        });
        $inner = null;
        $this->addListener('vendor/outer', 'outer', function () use (&$inner): string {
            $inner = $this->emitter('inner')->isolate()->resolve();

            return 'outer done';
        });
        $this->addListener('vendor/after', 'outer', static fn () => 'after');

        $outer = $this->emitter('outer')->isolate()->resolve();

        $this->assertSame(['outer done', 'after'], $outer->getAllResponse());
        $this->assertSame([], $outer->getFailures());
        $this->assertSame([null], $inner->getAllResponse());
        $this->assertSame('vendor/bad', $inner->getFailures()[0]['listener']);
    }

    public function testIsolatedNestedListenerThatThrowsAfterItsInnerTriggerIsStillContained(): void
    {
        $this->addListener('vendor/good', 'inner', static fn () => 'inner ok');
        $this->addListener('vendor/outer', 'outer', function (): never {
            $this->emitter('inner')->isolate()->resolve();
            throw new RuntimeException('outer boom');
        });
        $this->addListener('vendor/after', 'outer', static fn () => 'after');

        $outer = $this->emitter('outer')->isolate()->resolve();

        $this->assertSame([null, 'after'], $outer->getAllResponse());
        $this->assertSame('outer boom', $outer->getFailures()[0]['error']->getMessage());
    }

    public function testNestedNonIsolatedTriggerInsideAnIsolatedListenerStillUsesOnError(): void
    {
        $this->addListener('vendor/bad', 'inner', static function (): never {
            throw new RuntimeException('inner boom');
        });
        $inner = null;
        $this->addListener('vendor/outer', 'outer', function () use (&$inner): string {
            $inner = $this->emitter('inner')->resolve();

            return 'outer done';
        });

        $outer = $this->emitter('outer')->isolate()->resolve();

        $this->assertSame(['outer done'], $outer->getAllResponse());
        $this->assertSame([], $outer->getFailures());
        $this->assertSame(['inner'], $this->onErrorCalls(), 'per emitter: the inner trigger did not opt in');
        $this->assertSame([], $inner->getFailures());
    }

    public function testIsolateFalseRestoresTheDefault(): void
    {
        $this->addListener('vendor/bad', 'save', static function (): never {
            throw new RuntimeException('listener boom');
        });

        $emitter = $this->emitter('save')->isolate()->isolate(false)->resolve();

        $this->assertSame(['save'], $this->onErrorCalls());
        $this->assertSame([], $emitter->getFailures());
    }

    public function testIsolatedErrorFromTheCallbackStillPropagates(): void
    {
        $this->addListener('vendor/a', 'save', static fn () => 'a');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('callback boom');
        $this->emitter('save', function (): never {
            throw new RuntimeException('callback boom');
        })->isolate()->resolve();
    }

    public function testFireEventIsolatedContainsAControllerMethodListenerAndAnUnregisteredOne(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(self::SOURCE . ':methodEvent', 'ignored/path');
        $controller = new class(null) extends Controller {
            public function methodEvent(): never
            {
                throw new RuntimeException('method boom');
            }
        };
        $loader = $this->createMock(ClosureLoader::class);

        $thrown = $dispatcher->fireEventIsolated(self::SOURCE, 'methodEvent', [], $controller, $loader);
        $this->assertNull($thrown['value']);
        $this->assertSame('method boom', $thrown['error']->getMessage());
        $this->assertSame(['value' => null, 'error' => null], $dispatcher->fireEventIsolated(self::SOURCE, 'nothing', [], $controller, $loader));
    }

    // -- helpers ----------------------------------------------------------------

    private function emitter(string $event, ?callable $callback = null): EventEmitter
    {
        return new EventEmitter($this->distributor, $this->source, $event, null === $callback ? null : $callback(...));
    }

    /**
     * Register a closure listener of `$code` on `self::SOURCE:$event`.
     *
     * @param bool $defaultOnError keep Controller's own __onError (renders the error page)
     * @param bool $failClosed make __onError rethrow, as a transaction-aware consumer may
     */
    private function addListener(string $code, string $event, Closure $handler, bool $defaultOnError = false, bool $failClosed = false): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(self::SOURCE . ':' . $event, $handler);
        $module = $this->moduleMock($code, $dispatcher, $defaultOnError ? $this->controller(true) : $this->controller(false, $failClosed));
        $this->registry->registerListener(self::SOURCE, $event, $module);
    }

    private function controller(bool $default, bool $failClosed = false): Controller
    {
        if ($default) {
            return new class(null) extends Controller {};
        }
        $controller = new class(null) extends Controller {
            /** @var list<string> */
            public array $calls = [];

            public bool $failClosed = false;

            public function __onError(string $path, Throwable $exception): void
            {
                $this->calls[] = $path;
                if ($this->failClosed) {
                    throw new RuntimeException('fail-closed');
                }
            }
        };
        $controller->failClosed = $failClosed;
        $this->controllers[] = $controller;

        return $controller;
    }

    /** @return list<string> */
    private function onErrorCalls(): array
    {
        return \array_merge(...\array_map(static fn (object $c): array => $c->calls, $this->controllers) ?: [[]]);
    }

    private function moduleMock(string $code, EventDispatcher $dispatcher, Controller $controller): Module
    {
        $info = $this->createMock(ModuleInfo::class);
        $info->method('getCode')->willReturn($code);
        $loader = $this->createMock(ClosureLoader::class);
        $module = $this->createMock(Module::class);
        $module->method('getModuleInfo')->willReturn($info);
        $module->method('fireEvent')->willReturnCallback(
            static fn (string $c, string $e, array $a): mixed => $dispatcher->fireEvent($c, $e, $a, $controller, $loader),
        );
        $module->method('fireEventIsolated')->willReturnCallback(
            static fn (string $c, string $e, array $a): array => $dispatcher->fireEventIsolated($c, $e, $a, $controller, $loader),
        );

        return $module;
    }
}
