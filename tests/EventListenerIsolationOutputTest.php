<?php

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Contract\DistributorInterface;
use Razy\Controller;
use Razy\Distributor;
use Razy\Distributor\ModuleRegistry;
use Razy\Distributor\PrerequisiteResolver;
use Razy\Distributor\RouteDispatcher;
use Razy\Error\ErrorReporter;
use Razy\EventEmitter;
use Razy\Logger;
use Razy\Module;
use Razy\Module\ClosureLoader;
use Razy\Module\EventDispatcher;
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
        foreach (\glob($this->tempDir . '/*/default/package.php') ?: [] as $file) {
            @\unlink($file);
            @\rmdir(\dirname($file));
            @\rmdir(\dirname($file, 2));
        }
        @\rmdir($this->tempDir);
    }

    /** @return array<string, array{bool}> */
    public static function errorHandlers(): array
    {
        return ['no error handler' => [false], 'handler that throws on a notice' => [true]];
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

    // -- buffers that cannot be closed cleanly (F7, F8) ---------------------------------

    public function testACallbackThatThrowsWhenCleanedDoesNotEscapeIsolation(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(self::SOURCE . ':save', static function (): never {
            \ob_start(static function (string $buffer, int $phase): string {
                if (($phase & \PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
                    throw new LogicException('callback boom');
                }

                return $buffer;
            });
            echo 'dropped';

            throw new RuntimeException('real failure');
        });

        \ob_start();
        echo 'caller';
        $level = \ob_get_level();
        $outcome = null;
        $escaped = null;
        try {
            $outcome = $dispatcher->fireEventIsolated(self::SOURCE, 'save', [], $this->controller(), $this->createMock(ClosureLoader::class));
        } catch (Throwable $e) {
            $escaped = $e;
        }
        while (\ob_get_level() > $level) {
            @\ob_end_clean();
        }
        $response = (string) \ob_get_clean();

        $this->assertNull($escaped, 'a throw from an output callback while dropping stays inside isolation');
        $this->assertSame('real failure', $outcome['error']?->getMessage());
        $this->assertSame('caller', $response);
    }

    #[DataProvider('errorHandlers')]
    public function testANonRemovableBufferIsLeftOpenWithoutSpinning(bool $throwingHandler): void
    {
        $script = $this->tempDir . '-child.php';
        \file_put_contents($script, '<?php
require ' . \var_export(\dirname(__DIR__) . '/vendor/autoload.php', true) . ';
' . ($throwingHandler ? '// an error handler that throws on every notice, as many apps install
\set_error_handler(static function (int $no, string $str): never { throw new \ErrorException($str, 0, $no); });' : '') . '
$d = new Razy\Module\EventDispatcher();
$d->listen("v/s:ok", static function (): string {
    \ob_start(null, 0, \PHP_OUTPUT_HANDLER_STDFLAGS & ~\PHP_OUTPUT_HANDLER_REMOVABLE);
    echo "stuck";
    return "returned";
});
$d->listen("v/s:next", static fn (): string => "next");
$c = new class(null) extends Razy\Controller {};
$l = (new ReflectionClass(Razy\Module\ClosureLoader::class))->newInstanceWithoutConstructor();
$first = $d->fireEventIsolated("v/s", "ok", [], $c, $l);
$second = $d->fireEventIsolated("v/s", "next", [], $c, $l);
\fwrite(\STDERR, \json_encode([$first["error"]?->getMessage(), $second]));
');
        $process = \proc_open([\PHP_BINARY, '-d', 'display_errors=0', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        \stream_set_blocking($pipes[2], false);
        $deadline = \microtime(true) + 10;
        while (\microtime(true) < $deadline && \proc_get_status($process)['running']) {
            \usleep(20000);
        }
        $hung = \proc_get_status($process)['running'];
        if ($hung) {
            \proc_terminate($process, 9);
        }
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($process);
        @\unlink($script);

        $this->assertFalse($hung, 'closing the buffers must stop when PHP refuses, never spin');
        $decoded = \json_decode($stderr, true);
        $this->assertSame('next', $decoded[1]['value'], 'the next listener still runs');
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
    private function emitterWith(array $listeners): EventEmitter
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

        return new EventEmitter($distributor, $source, 'save');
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
