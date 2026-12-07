<?php

declare(strict_types=1);

namespace Razy\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Controller;
use Razy\Module\ClosureLoader;
use Razy\Module\EventDispatcher;
use RuntimeException;
use Throwable;

/**
 * Isolated listeners whose output buffers cannot be closed cleanly: closing never spins and
 * never throws out of isolation.
 */
#[CoversClass(EventDispatcher::class)]
class EventListenerIsolationBufferEdgesTest extends TestCase
{
    private const SOURCE = 'vendor/source';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = \sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'razy_isolate_edges_' . \uniqid();
    }

    /** @return array<string, array{bool}> */
    public static function errorHandlers(): array
    {
        return ['no error handler' => [false], 'handler that throws on a notice' => [true]];
    }

    public function testACallbackThatThrowsWhenFlushedIsAContainedFailure(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(self::SOURCE . ':save', static function (): string {
            \ob_start(static function (string $buffer, int $phase): string {
                if (($phase & \PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                    throw new LogicException('flush boom');
                }

                return $buffer;
            });
            echo 'dropped';

            return 'returned';
        });

        \ob_start();
        echo 'caller';
        $level = \ob_get_level();
        $outcome = $dispatcher->fireEventIsolated(self::SOURCE, 'save', [], $this->controller(), $this->createMock(ClosureLoader::class));
        $afterLevel = \ob_get_level();
        $response = (string) \ob_get_clean();

        $this->assertSame($level, $afterLevel);
        $this->assertSame('flush boom', $outcome['error']?->getMessage());
        $this->assertNull($outcome['value']);
        $this->assertSame('caller', $response);
    }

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
\fwrite(\STDERR, \json_encode([["value" => $first["value"], "error" => $first["error"]?->getMessage()], $second]));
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
        $this->assertSame(['value' => 'returned', 'error' => null], $decoded[0], 'a successful listener keeps its value when PHP refuses to remove its buffer');
        $this->assertSame('next', $decoded[1]['value'], 'the next listener still runs');
    }

    private function controller(): Controller
    {
        return new class(null) extends Controller {
            public function __onError(string $path, Throwable $exception): void
            {
            }
        };
    }
}
