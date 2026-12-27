<?php

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Thread;
use Razy\ThreadManager;

/**
 * ThreadManager with real processes, each a made-up job for this PHP.
 */
#[CoversClass(ThreadManager::class)]
final class ThreadManagerTest extends TestCase
{
    /** @var list<string> What PHP complained about */
    private array $complaints = [];

    protected function setUp(): void
    {
        \set_error_handler(function (int $level, string $message): bool {
            $this->complaints[] = $message;

            return true;
        });
    }

    protected function tearDown(): void
    {
        \restore_error_handler();
    }

    /** @return iterable<string, array{int}> */
    public static function timeouts(): iterable
    {
        yield 'at once' => [0];
        yield 'after a while' => [100];
    }

    public function testAskingForTheStatusDoesNotStopAProcess(): void
    {
        $threads = new ThreadManager();
        $thread = $threads->spawnPHPFile('echo "started, "; usleep(300000); echo "finished";');

        $looks = $this->askUntilFinished($threads, $thread);

        $this->assertSame([Thread::STATUS_COMPLETED, 0, 'started, finished'], [$thread->getStatus(), $thread->getExitCode(), $thread->getStdout()]);
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertGreaterThan(1, $looks, 'It says "running" and does not wait.');
        }
        $this->assertSame([], $this->complaints);
    }

    public function testTheStatusTellsThatAProcessFailed(): void
    {
        $threads = new ThreadManager();
        $thread = $threads->spawnPHPFile('fwrite(STDERR, "no luck"); exit(3);');

        $this->askUntilFinished($threads, $thread);

        $this->assertSame([Thread::STATUS_FAILED, 3, 'no luck'], [$thread->getStatus(), $thread->getExitCode(), $thread->getStderr()]);
        $this->assertSame([], $this->complaints);
    }

    public function testAZeroIsOutputToo(): void
    {
        $threads = new ThreadManager();
        $thread = $threads->spawnPHPFile('foreach ([1, 0, 0] as $digit) { echo $digit; fwrite(STDERR, "0"); usleep(100000); }');

        $this->askUntilFinished($threads, $thread);

        $this->assertSame(['100', '000'], [$thread->getStdout(), $thread->getStderr()]);
    }

    public function testTheQueueMovesOnWhenOnlyTheStatusIsAsked(): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $first = $threads->spawnPHPFile('usleep(100000); echo "first";');
        $second = $threads->spawnPHPFile('echo "second";');
        $this->assertSame(Thread::STATUS_PENDING, $threads->status($second->getId()));

        $this->askUntilFinished($threads, $first, $second);

        $this->assertSame(['first', 'second'], [$first->getStdout(), $second->getStdout()]);
    }

    #[DataProvider('timeouts')]
    public function testATimeoutStillStopsTheProcess(int $timeout): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP waits for the output of a process on Windows, so the job ends before the timeout is looked at.');
        }
        $trace = \sys_get_temp_dir() . '/razy-thread-' . \bin2hex(\random_bytes(6));
        $threads = new ThreadManager();
        $thread = $threads->spawnPHPFile('usleep(500000); touch(' . \var_export($trace, true) . ');');

        $this->assertNull($threads->await($thread->getId(), $timeout));

        $this->assertSame([Thread::STATUS_FAILED, 'Thread timeout.'], [$thread->getStatus(), $thread->getError()?->getMessage()]);
        // await() only comes back when the process is gone, so nothing can write it later
        $this->assertFileDoesNotExist($trace);
    }

    /** Asks for the status of all of them again and again. Returns how often. */
    private function askUntilFinished(ThreadManager $threads, Thread ...$jobs): int
    {
        for ($looks = 1, $end = \microtime(true) + 20; \microtime(true) < $end; ++$looks) {
            foreach ($jobs as $job) {
                $threads->status($job->getId());
            }
            if (!\array_filter($jobs, static fn (Thread $job): bool => !$job->isFinished())) {
                return $looks;
            }
            \usleep(10000);
        }
        $this->fail('Not finished after 20 seconds.');
    }
}
