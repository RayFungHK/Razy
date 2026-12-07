<?php

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Contract\DistributorInterface;
use Razy\Controller;
use Razy\Distributor;
use Razy\Distributor\ModuleRegistry;
use Razy\Distributor\PrerequisiteResolver;
use Razy\Distributor\RouteDispatcher;
use Razy\Error;
use Razy\Error\ErrorReporter;
use Razy\EventEmitter;
use Razy\Http\Headers;
use Razy\Logger;
use Razy\Module;
use Razy\Module\ClosureLoader;
use Razy\Module\EventDispatcher;
use Razy\RuntimeMode;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Isolated listeners: output buffers, failure slots, and the real Module wiring.
 */
#[CoversClass(EventEmitter::class)]
#[CoversClass(EventDispatcher::class)]
#[CoversClass(Module::class)]
class EventListenerIsolationOutputTest extends TestCase
{
    private const SOURCE = 'vendor/source';

    private string $tempDir;

    private ?Distributor $dist = null;

    protected function setUp(): void
    {
        $this->tempDir = \sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'razy_isolate_test_' . \uniqid();
        ErrorReporter::setLogger(new Logger(null, 'debug', 'Y-m-d', true));
    }

    protected function tearDown(): void
    {
        ErrorReporter::setLogger(null);
        RuntimeMode::simulateWeb(false);
        Headers::isCapturing() && Headers::stopCapture();
        foreach (\glob($this->tempDir . '/*/default/package.php') ?: [] as $file) {
            @\unlink($file);
            @\rmdir(\dirname($file));
            @\rmdir(\dirname($file, 2));
        }
        @\rmdir($this->tempDir);
    }

    // -- output buffers (F1) -----------------------------------------------------

    public function testFailedListenerOutputAndBuffersAreDiscardedAndTheLevelIsRestored(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(self::SOURCE . ':save', static function (): never {
            echo 'LISTENER-PARTIAL';
            \ob_start();
            echo 'INNER-BUFFERED';

            throw new RuntimeException('mid-render');
        });

        \ob_start();
        echo 'caller';
        $level = \ob_get_level();
        $outcome = $dispatcher->fireEventIsolated(self::SOURCE, 'save', [], $this->controller(), $this->createMock(ClosureLoader::class));
        $afterLevel = \ob_get_level();
        $response = (string) \ob_get_clean();

        $this->assertSame($level, $afterLevel, 'the buffer the listener opened is closed');
        $this->assertSame('caller', $response, 'the failed listener adds nothing to the response');
        $this->assertSame('mid-render', $outcome['error']?->getMessage());
        $this->assertNull($outcome['value']);
    }

    public function testSuccessfulListenerOutputReachesTheCallersBufferInOrder(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(self::SOURCE . ':save', static function (): string {
            echo '[one]';
            \ob_start();
            echo '[left-open]';

            return 'done';
        });

        \ob_start();
        echo 'caller:';
        $level = \ob_get_level();
        $outcome = $dispatcher->fireEventIsolated(self::SOURCE, 'save', [], $this->controller(), $this->createMock(ClosureLoader::class));
        $afterLevel = \ob_get_level();
        $response = (string) \ob_get_clean();

        $this->assertSame($level, $afterLevel);
        $this->assertSame('caller:[one][left-open]', $response);
        $this->assertSame(['value' => 'done', 'error' => null], $outcome);
    }

    // -- failure slots (F3) --------------------------------------------------------

    public function testFailureRecordsItsSlotAndTheListIsPerResolve(): void
    {
        $emitter = $this->emitterWith([
            'vendor/a' => static fn () => null,
            'vendor/bad' => static function (): never {
                throw new RuntimeException('boom');
            },
        ]);
        $emitter->isolate()->resolve();

        $this->assertSame([null, null], $emitter->getAllResponse());
        $this->assertCount(1, $emitter->getFailures());
        $this->assertSame(1, $emitter->getFailures()[0]['slot'], 'slot 1 failed; slot 0 returned null on purpose');

        $emitter->resolve();

        $this->assertCount(4, $emitter->getAllResponse(), 'responses accumulate across resolves (unchanged)');
        $this->assertCount(1, $emitter->getFailures(), 'failures are those of the last resolve()');
        $this->assertSame(3, $emitter->getFailures()[0]['slot']);
    }

    public function testADefaultResolveClearsTheFailureList(): void
    {
        $emitter = $this->emitterWith([
            'vendor/bad' => static function (): never {
                throw new RuntimeException('boom');
            },
        ]);
        $emitter->isolate()->resolve();
        $this->assertCount(1, $emitter->getFailures());

        $emitter->isolate(false);
        $emitter->resolve();

        $this->assertSame([], $emitter->getFailures());
    }

    // -- a real Module (F2) --------------------------------------------------------

    public function testRealModuleContainsAThrowingListenerAndSkipsOnError(): void
    {
        $source = $this->realModule(self::SOURCE);
        $listener = $this->realModule('vendor/listener');
        $good = $this->realModule('vendor/good');
        $controller = new class($listener) extends Controller {
            public int $onErrorCalls = 0;

            public function __onError(string $path, Throwable $exception): void
            {
                ++$this->onErrorCalls;
            }
        };
        $this->inject($listener, 'controller', $controller);
        $this->inject($good, 'controller', new class($good) extends Controller {
        });
        $listener->listen(self::SOURCE . ':save', static function (): never {
            throw new RuntimeException('real boom');
        });
        $good->listen(self::SOURCE . ':save', static fn (): string => 'good');
        $emitter = $source->createEmitter('save')->isolate()->resolve();

        $this->assertSame([null, 'good'], $emitter->getAllResponse());
        $this->assertSame(0, $controller->onErrorCalls, 'Module::fireEventIsolated() does not use the hook');
        $this->assertSame('vendor/listener', $emitter->getFailures()[0]['listener']);
        $this->assertSame('real boom', $emitter->getFailures()[0]['error']->getMessage());
    }

    // -- known limits (documented; these tests pin today's behaviour) -------------------

    /**
     * KNOWN LIMIT: a nested trigger that does not opt in still goes to its listener's
     * __onError(). The default hook clears only the top buffer, which is the isolated
     * outer listener's buffer, so its error page is appended to the caller's body
     * instead of replacing it. Opt the inner emitter in too. Pinned so a change to the
     * error renderer is a deliberate one.
     */
    public function testKnownLimitNestedNonIsolatedErrorPageIsAppendedToTheCallerBody(): void
    {
        RuntimeMode::simulateWeb(true);
        Headers::startCapture();
        $inner = new EventDispatcher();
        $inner->listen(self::SOURCE . ':in', static function (): never {
            throw new RuntimeException('inner boom');
        });
        $outer = new EventDispatcher();
        $controller = new class(null) extends Controller {
        };
        $loader = $this->createMock(ClosureLoader::class);
        $outer->listen(self::SOURCE . ':out', static function () use ($inner, $controller, $loader): string {
            echo '[outer-partial]';
            $inner->fireEvent(self::SOURCE, 'in', [], $controller, $loader);

            return 'ok';
        });

        \ob_start();
        echo 'CALLER-BODY|';
        $outcome = $outer->fireEventIsolated(self::SOURCE, 'out', [], $controller, $loader);
        $response = (string) \ob_get_clean();
        Headers::stopCapture();
        RuntimeMode::simulateWeb(false);

        $this->assertSame('ok', $outcome['value']);
        $this->assertStringContainsString('CALLER-BODY|', $response, 'the caller body is not replaced');
        $this->assertStringContainsString(Error::DEFAULT_HEADING, $response, 'the error page is appended');
    }

    /**
     * KNOWN LIMIT: `slot` is an index into getAllResponse() only when resolve() returns. A
     * per-listener callback that throws after a failure makes resolve() exit before that
     * listener's response is appended.
     */
    public function testKnownLimitSlotIsOnlyValidWhenResolveReturns(): void
    {
        $emitter = $this->emitterWith([
            'vendor/bad' => static function (): never {
                throw new RuntimeException('boom');
            },
        ], function (): never {
            throw new RuntimeException('callback boom');
        });

        try {
            $emitter->isolate()->resolve();
            $this->fail('the callback exception propagates');
        } catch (RuntimeException $e) {
            $this->assertSame('callback boom', $e->getMessage());
        }

        $this->assertCount(1, $emitter->getFailures());
        $this->assertSame(0, $emitter->getFailures()[0]['slot']);
        $this->assertSame([], $emitter->getAllResponse(), 'no response was appended, so slot 0 does not exist');
    }

    // -- helpers ---------------------------------------------------------------------

    private function controller(): Controller
    {
        return new class(null) extends Controller {
            public function __onError(string $path, Throwable $exception): void
            {
            }
        };
    }

    /**
     * @param array<string, Closure> $listeners module code => handler of `self::SOURCE:save`
     */
    private function emitterWith(array $listeners, ?Closure $callback = null): EventEmitter
    {
        $registry = new ModuleRegistry(new stdClass());
        foreach ($listeners as $code => $handler) {
            $dispatcher = new EventDispatcher();
            $dispatcher->listen(self::SOURCE . ':save', $handler);
            $info = $this->createMock(\Razy\ModuleInfo::class);
            $info->method('getCode')->willReturn($code);
            $loader = $this->createMock(ClosureLoader::class);
            $controller = $this->controller();
            $module = $this->createMock(Module::class);
            $module->method('getModuleInfo')->willReturn($info);
            $module->method('fireEvent')->willReturnCallback(
                static fn (string $c, string $e, array $a): mixed => $dispatcher->fireEvent($c, $e, $a, $controller, $loader),
            );
            $module->method('fireEventIsolated')->willReturnCallback(
                static fn (string $c, string $e, array $a): array => $dispatcher->fireEventIsolated($c, $e, $a, $controller, $loader),
            );
            $registry->registerListener(self::SOURCE, 'save', $module);
        }
        $distributor = $this->createMock(DistributorInterface::class);
        $distributor->method('getRegistry')->willReturn($registry);
        $sourceInfo = $this->createMock(\Razy\ModuleInfo::class);
        $sourceInfo->method('getCode')->willReturn(self::SOURCE);
        $source = $this->createMock(Module::class);
        $source->method('getModuleInfo')->willReturn($sourceInfo);

        return new EventEmitter($distributor, $source, 'save', $callback);
    }

    private function dist(): Distributor
    {
        if (null === $this->dist) {
            $dist = $this->createMock(Distributor::class);
            $dist->method('isStrict')->willReturn(false);
            $dist->method('getCode')->willReturn('test-dist');
            $dist->method('getSiteURL')->willReturn('/site/');
            $dist->method('getContainer')->willReturn(null);
            $dist->method('getRouter')->willReturn($this->createMock(RouteDispatcher::class));
            $dist->method('getRegistry')->willReturn(new ModuleRegistry($dist));
            $dist->method('getPrerequisites')->willReturn($this->createMock(PrerequisiteResolver::class));
            $this->dist = $dist;
        }

        return $this->dist;
    }

    private function realModule(string $code): Module
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . \str_replace('/', '_', $code);
        \mkdir($path . DIRECTORY_SEPARATOR . 'default', 0o777, true);
        \file_put_contents($path . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR . 'package.php', '<?php return [];');

        return new Module($this->dist(), $path, ['module_code' => $code, 'author' => 'Test Author']);
    }

    private function inject(Module $module, string $property, object $value): void
    {
        $ref = new ReflectionProperty(Module::class, $property);
        $ref->setAccessible(true);
        $ref->setValue($module, $value);
    }
}
