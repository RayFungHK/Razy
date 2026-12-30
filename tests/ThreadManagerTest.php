<?php

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use ErrorException;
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

    /** @var string A file for the jobs: one waits for it, or one writes it */
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = \sys_get_temp_dir() . '/razy-thread-' . \bin2hex(\random_bytes(6));
        \set_error_handler(function (int $level, string $message): bool {
            $this->complaints[] = $message;

            return true;
        });
    }

    protected function tearDown(): void
    {
        \restore_error_handler();
        if (\is_file($this->file)) {
            \unlink($this->file);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function timeouts(): iterable
    {
        yield 'at once' => [0];
        yield 'after a while' => [100];
    }

    /** @return iterable<string, array{?string}> */
    public static function ids(): iterable
    {
        yield 'an ID as it comes' => [null];
        yield 'an ID of digits only' => ['1234567890123456'];
    }

    /** @return iterable<string, array{Closure(ThreadManager): Thread}> Jobs that tell their number and then last for half a minute */
    public static function longJobs(): iterable
    {
        yield 'a PHP file' => [static fn (ThreadManager $threads): Thread => $threads->spawnPHPFile('echo getmypid(); sleep(30);')];
        yield 'PHP code' => [static fn (ThreadManager $threads): Thread => $threads->spawnPHPCode('echo getmypid(); sleep(30);')];
        yield 'a program with arguments' => [static fn (ThreadManager $threads): Thread => $threads->spawnProcessCommand(PHP_BINARY, ['-r', 'echo getmypid(); sleep(30);'])];
        yield 'a quoted program, variables and a redirection' => [static fn (ThreadManager $threads): Thread => $threads->spawnProcessCommand(\escapeshellarg(PHP_BINARY) . ' -r "echo getmypid(); sleep(30);" "$HOME" ${HOME} a#b 2>&1')];
        yield 'a program that is found by its name' => [static fn (ThreadManager $threads): Thread => $threads->spawnProcessCommand('sh', ['-c', 'echo $$; exec sleep 30'])];
        yield 'a program that is found from its folder' => [static fn (ThreadManager $threads): Thread => $threads->spawnProcessCommand("'bin/sh' -c 'echo $$; exec sleep 30'", [], ['cwd' => '/'])];
        yield 'a program with a very long argument' => [static fn (ThreadManager $threads): Thread => $threads->spawnProcessCommand('sh -c "echo \$\$; exec sleep 30" "' . \str_repeat('x', 100000) . '"')];
        yield 'a job that ignores the signal' => [static fn (ThreadManager $threads): Thread => $threads->spawnProcessCommand('trap "" TERM; echo $$; exec sleep 30')];
    }

    /** @return iterable<string, array{string}> What a job does until it is stopped */
    public static function work(): iterable
    {
        yield 'nothing to tell' => [':'];
        yield 'more to tell than a pipe takes' => ['echo "$word"'];
    }

    /** @return iterable<string, array{string}> */
    public static function commandLines(): iterable
    {
        yield 'a command of the shell' => ['exit 3'];
        yield 'a command of the shell that is a program too' => ['echo \'one\ntwo\''];
        yield 'the same in quotes' => ['"echo" \'one\ntwo\''];
        yield 'a name that the shell takes for an option' => ['+o'];
        yield 'a variable for one program' => ['WORD=one sh -c \'echo $WORD\''];
        yield 'two programs' => ['cd / && pwd'];
        yield 'two programs without spaces' => ['sh -c "echo one";echo two'];
        yield 'two lines' => ["sh -c 'echo one'\necho two"];
        yield 'a pipe' => ['printenv HOME | wc -l'];
        yield 'a group' => ['(exit 4)'];
        yield 'a loop' => ['for word in one two; do echo $word; done'];
        yield 'a job in the background of the job' => ['sh -c "echo one" & wait'];
        yield 'exec, as advised until now' => ['exec sh -c "echo one"'];
        yield 'separators in quotes' => ['sh -c \'echo "one;two" & wait\' "a;b" 2>&1'];
        yield 'quotes in comments' => ["sh -c 'echo one' # '\necho two # '"];
        yield 'a quote in a comment of a substitution' => ["sh -c 'echo one' x \"\$(echo a # \"'\"\n)\" ; echo two \\'"];
        yield 'a quote in a substitution of the old kind' => ["sh -c 'echo one' x `echo \\\\'` ; echo two \\'"];
        yield 'a quote in quotes in quotes' => ["sh -c 'echo one' x \"\${WORD:-\"'\"}\" ; echo two \\'"];
        yield 'variables and a sign that starts no comment' => ['sh -c \'echo "$1 $2 $3"\' x "$HOME;" ${HOME} a#b\;c'];
        yield 'a program that is missing' => ['no-such-program one'];
        yield 'a file that is no program' => ['/ one'];
        yield 'an end by a signal' => ['sh -c \'kill -9 $$\''];
    }

    public function testAskingForTheStatusDoesNotStopAProcess(): void
    {
        $threads = new ThreadManager();
        $thread = $threads->spawnPHPFile('echo "started, "; ' . $this->waitForTheFile());

        // On Windows PHP waits for the output of a process, so a look only comes back when the job has ended
        for ($looks = PHP_OS_FAMILY === 'Windows' ? 0 : 3; $looks > 0; --$looks) {
            $this->assertSame(Thread::STATUS_RUNNING, $threads->status($thread->getId()));
        }
        \touch($this->file);
        $this->askUntilFinished($threads, $thread);

        $this->assertSame([Thread::STATUS_COMPLETED, 0, 'started, in time'], [$thread->getStatus(), $thread->getExitCode(), $thread->getStdout()]);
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
        $thread = $threads->spawnPHPFile('echo 0; fwrite(STDERR, "0");');

        $this->askUntilFinished($threads, $thread);

        $this->assertSame(['0', '0'], [$thread->getStdout(), $thread->getStderr()]);
    }

    public function testTheQueueMovesOnWhenOnlyTheStatusIsAsked(): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $first = $threads->spawnPHPFile($this->waitForTheFile());
        $second = $threads->spawnPHPFile('echo "second";');
        $this->assertSame(Thread::STATUS_PENDING, $second->getStatus());

        // Only the waiting one is asked for
        \touch($this->file);
        $this->askUntilFinished($threads, $second);

        $this->assertSame(['in time', 'second'], [$first->getStdout(), $second->getStdout()]);
    }

    public function testAWaitingThreadCanBeAwaitedAlone(): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $first = $threads->spawnPHPFile('usleep(100000); echo "first";');
        $second = $threads->spawnPHPFile('echo "second";');

        $this->assertSame('second', $threads->await($second->getId())['stdout'] ?? null);
        $this->assertSame('first', $threads->await($first->getId())['stdout'] ?? null, 'The result of the other one got lost.');
    }

    public function testAllThreadsCanBeJoinedInAnyOrder(): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(2);
        $jobs = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $word) {
            $jobs[] = $threads->spawnPHPFile('echo "' . $word . '";');
        }
        $jobs[] = $threads->spawn(static fn (): array => ['stdout' => 'f']);
        $jobs[] = $threads->spawn(static fn (): array => ['stdout' => 'g']);

        $results = $threads->joinAll(\array_reverse($jobs));

        $this->assertSame(['g', 'f', 'e', 'd', 'c', 'b', 'a'], \array_column($results, 'stdout'));
        $this->assertSame(\array_map(static fn (Thread $job): string => $job->getId(), \array_reverse($jobs)), \array_map(\strval(...), \array_keys($results)));
        $this->assertNull($threads->getThread($jobs[0]->getId()), 'A thread whose result was fetched is forgotten.');
    }

    public function testAWaitingThreadStartsAsSoonAsThereIsAPlace(): void
    {
        $this->skipOnWindows();
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $long = $threads->spawnProcessCommand('sleep', ['30']);
        $second = $threads->spawnProcessCommand('sleep', ['30']);
        $third = $threads->spawnProcessCommand('sleep', ['30']);
        $this->assertSame([Thread::STATUS_PENDING, Thread::STATUS_PENDING], [$second->getStatus(), $third->getStatus()]);

        // Because of a timeout
        $threads->await($long->getId(), 0);
        $this->assertSame([Thread::STATUS_RUNNING, Thread::STATUS_PENDING], [$second->getStatus(), $third->getStatus()]);

        // Because of a higher limit
        $threads->setMaxConcurrency(2);
        $this->assertSame([Thread::STATUS_RUNNING, Thread::STATUS_RUNNING], [$second->getStatus(), $third->getStatus()]);

        $threads->joinAll([$second, $third], 0);
    }

    public function testTheQueueMovesOnWithoutAnyQuestion(): void
    {
        $this->skipOnWindows();
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $threads->spawnPHPFile('echo "first";');
        $second = $threads->spawnPHPFile('echo "second";');

        // Nobody asks, but each new job looks for a free place, and the oldest one gets it
        for ($end = \microtime(true) + 20; $second->getStatus() === Thread::STATUS_PENDING && \microtime(true) < $end; \usleep(50000)) {
            $last = $threads->spawnPHPFile('echo "later";');
            $this->assertSame(Thread::STATUS_PENDING, $last->getStatus());
        }

        $this->assertNotSame(Thread::STATUS_PENDING, $second->getStatus(), 'It never got the place of the first one.');
        $this->assertSame('second', $threads->await($second->getId())['stdout'] ?? null);
    }

    public function testTheQueueMovesOnWhileAnotherThreadIsAwaited(): void
    {
        $this->skipOnWindows();
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(2);
        // The first job only ends when the last one has run. The second one frees the place for it, and fills its pipe before
        $first = $threads->spawnPHPFile($this->waitForTheFile());
        $second = $threads->spawnPHPFile('echo str_repeat("x", 1000000);');
        $threads->spawnPHPFile('touch(' . \var_export($this->file, true) . ');');

        $this->assertSame('in time', $threads->await($first->getId())['stdout'] ?? null);
        $this->assertSame(1000000, \strlen($second->getStdout()));
    }

    public function testAWaitingThreadCanTimeOut(): void
    {
        $this->skipOnWindows();
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $first = $threads->spawnProcessCommand('sleep', ['30']);
        $second = $threads->spawnProcessCommand('touch', [$this->file]);
        $third = $threads->spawnPHPFile('echo "third";');

        $this->assertNull($threads->await($second->getId(), 50));
        $this->assertSame([Thread::STATUS_FAILED, 'Thread timeout.'], [$second->getStatus(), $second->getError()?->getMessage()]);
        $this->assertSame([Thread::STATUS_RUNNING, Thread::STATUS_PENDING], [$first->getStatus(), $third->getStatus()], 'The timeout is only for the second one.');

        $threads->await($first->getId(), 0);
        $this->assertSame('third', $threads->await($third->getId())['stdout'] ?? null);
        $this->assertFileDoesNotExist($this->file, 'A job that timed out in the queue never starts.');
    }

    public function testAThreadWhoseTimeIsOverDoesNotGetAFreePlace(): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $first = $threads->spawnPHPFile($this->waitForTheFile());
        $second = $threads->spawnPHPFile('echo "second";');
        $this->endBehindTheBackOfTheManager($first);

        $this->assertNull($threads->await($second->getId(), 0));

        $this->assertSame([Thread::STATUS_FAILED, 'Thread timeout.'], [$second->getStatus(), $second->getError()?->getMessage()]);
        $this->assertSame(0.0, $second->getStartedAt(), 'It started, although its time was over.');
    }

    #[DataProvider('ids')]
    public function testAThreadWhoseTimeRunsOutWhileOthersStartDoesNotGetAFreePlace(?string $id): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(2);
        $running = [$threads->spawnPHPFile($this->waitForTheFile()), $threads->spawnPHPFile($this->waitForTheFile())];
        // PHP complains about the list when it starts this job, and the application takes its time over that
        $threads->spawnPHPFile('echo "slow";', null, ['env' => ['NAME' => ['a list is no value']]]);
        $last = $threads->spawnPHPFile('echo "last";');
        if ($id !== null) {
            $last = (function (string $old) use ($id): Thread {
                $this->queue[$id] = $this->queue[$old];
                unset($this->queue[$old], $this->threads[$old]);

                return $this->threads[$id] = new Thread($id);
            })->call($threads, $last->getId());
        }
        $this->endBehindTheBackOfTheManager(...$running);
        \set_error_handler(static function (): bool {
            \usleep(100000);

            return true;
        });

        try {
            $this->assertNull($threads->await($last->getId(), 50));
        } finally {
            \restore_error_handler();
        }

        $this->assertSame([Thread::STATUS_FAILED, 'Thread timeout.'], [$last->getStatus(), $last->getError()?->getMessage()]);
        $this->assertSame(0.0, $last->getStartedAt(), 'It started, although its time was over.');
    }

    public function testAProblemWithOneJobDoesNoHarmToTheOthers(): void
    {
        $threads = new ThreadManager();
        $threads->setMaxConcurrency(1);
        $first = $threads->spawnPHPFile($this->waitForTheFile());
        $second = $threads->spawnPHPFile('echo "second";', null, ['env' => ['NAME' => ['a list is no value']]]);
        $third = $threads->spawnPHPFile('echo "third";');
        // As many applications do. PHP complains about the list
        \set_error_handler(static fn (int $level, string $message): bool => throw new ErrorException($message));

        try {
            \touch($this->file);
            $results = $threads->joinAll([$first, $second, $third]);
        } finally {
            \restore_error_handler();
        }

        $this->assertSame(['in time', null, 'third'], \array_map(static fn (?array $result): ?string => $result['stdout'] ?? null, \array_values($results)));
        $this->assertSame([Thread::STATUS_FAILED, 'Array to string conversion'], [$second->getStatus(), $second->getError()?->getMessage()]);
    }

    public function testAJobThatCannotStartLeavesNoFileBehind(): void
    {
        $files = static fn (): array => \glob(\sys_get_temp_dir() . '/razy_threads_' . \getmypid() . '/*') ?: [];
        $before = $files();
        \set_error_handler(static fn (int $level, string $message): bool => throw new ErrorException($message));

        try {
            $thread = (new ThreadManager())->spawnPHPFile('echo "one";', null, ['env' => ['NAME' => ['a list is no value']]]);
        } finally {
            \restore_error_handler();
        }

        $this->assertSame(Thread::STATUS_FAILED, $thread->getStatus());
        $this->assertSame($before, $files());
    }

    #[DataProvider('timeouts')]
    public function testATimeoutStillStopsTheProcess(int $timeout): void
    {
        $this->skipOnWindows();
        $threads = new ThreadManager();
        $thread = $threads->spawnProcessCommand('sleep 30');
        $start = \microtime(true);

        $this->assertNull($threads->await($thread->getId(), $timeout));

        $this->assertSame([Thread::STATUS_FAILED, 'Thread timeout.'], [$thread->getStatus(), $thread->getError()?->getMessage()]);
        // await() waits for the end of the process, so without the signal it would last as long as the job
        $this->assertLessThan(20, \microtime(true) - $start);
    }

    #[DataProvider('longJobs')]
    public function testATimeoutEndsTheJobAndNotOnlyAShellAroundIt(Closure $spawn): void
    {
        $this->skipOnWindows();
        if (!\function_exists('posix_kill')) {
            $this->markTestSkipped('Needs the extension posix to look for the job.');
        }
        $threads = new ThreadManager();
        $thread = $spawn($threads);
        for ($end = \microtime(true) + 20; $thread->getStdout() === '' && \microtime(true) < $end; \usleep(10000)) {
            $threads->status($thread->getId());
        }
        $number = (int) $thread->getStdout();
        $this->assertGreaterThan(0, $number, $thread->getStderr());
        $start = \microtime(true);

        $this->assertNull($threads->await($thread->getId(), 0));

        $this->assertFalse(\posix_kill($number, 0), 'The job is still there.');
        $this->assertLessThan(20, \microtime(true) - $start);
    }

    #[DataProvider('work')]
    public function testAJobHasTimeToCleanUpAfterATimeout(string $work): void
    {
        $this->skipOnWindows();
        $threads = new ThreadManager();
        $thread = $threads->spawnProcessCommand('word=$(printf "%200000s" x); trap "echo cleaned up; exit" TERM; echo ready; while :; do ' . $work . '; done');
        for ($end = \microtime(true) + 20; $thread->getStdout() === '' && \microtime(true) < $end; \usleep(10000)) {
            $threads->status($thread->getId());
        }

        $this->assertNull($threads->await($thread->getId(), 0));

        $this->assertStringEndsWith("\ncleaned up\n", $thread->getStdout());
    }

    #[DataProvider('commandLines')]
    public function testACommandLineMeansTheSameAsInTheShell(string $line): void
    {
        $this->skipOnWindows();
        $shell = \proc_open(['/bin/sh', '-c', $line], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $output = \stream_get_contents($pipes[1]);
        $end = \proc_close($shell);

        $threads = new ThreadManager();
        $thread = $threads->spawnProcessCommand($line);
        $threads->await($thread->getId());

        $this->assertSame([$output, $end, $line], [$thread->getStdout(), $thread->getExitCode(), $thread->getCommand()]);
    }

    private function skipOnWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP waits for the output of a process on Windows, so a job ends before anything else is looked at.');
        }
    }

    /** PHP code for a job that waits for the file, for half a minute at most, and tells whether it came. */
    private function waitForTheFile(): string
    {
        return 'for ($i = 0; $i < 3000 && !is_file(' . \var_export($this->file, true) . '); ++$i) { usleep(10000); } echo $i < 3000 ? "in time" : "too late";';
    }

    /** Lets jobs that wait for the file end. The manager has not noticed it yet. */
    private function endBehindTheBackOfTheManager(Thread ...$jobs): void
    {
        \touch($this->file);
        for ($end = \microtime(true) + 20; $jobs && \microtime(true) < $end; \usleep(10000)) {
            $jobs = \array_filter($jobs, static fn (Thread $job): bool => \proc_get_status($job->getProcess())['running']);
        }
    }

    /** Asks for the status of all of them again and again. */
    private function askUntilFinished(ThreadManager $threads, Thread ...$jobs): void
    {
        for ($end = \microtime(true) + 20; \microtime(true) < $end; \usleep(10000)) {
            foreach ($jobs as $job) {
                $threads->status($job->getId());
            }
            if (!\array_filter($jobs, static fn (Thread $job): bool => !$job->isFinished())) {
                return;
            }
        }
        $this->fail('Not finished after 20 seconds.');
    }
}
