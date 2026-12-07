<?php

/**
 * R1: the FileNonceStore directory lock. It is a private file (0600), a claim waits
 * for it only up to its limit and then fails closed (503 at the endpoint), a takeover
 * that finds no file only creates, and a failed sweep never refuses a claim that was
 * already written.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\NonceStore\FileNonceStore;
use Razy\Bridge\NonceStore\NonceStoreException;

#[CoversClass(FileNonceStore::class)]
final class BridgeFileNonceStoreLockTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/razy-bridge-lock-' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        BridgeHttpFixture::removeDir($this->dir);
    }

    public function testTheLockFileIsPrivate(): void
    {
        (new FileNonceStore($this->dir, 0))->sweep(self::NOW);

        if (\DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0o600, \fileperms($this->dir . '/.lock') & 0o777);
        }
    }

    public function testAHeldLockMakesATakeoverFailClosedWithinItsLimit(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is needed to wait in another process.');
        }
        (new FileNonceStore($this->dir, 0))->claim('k:n1', self::NOW - 500, self::NOW - 600); // expired claim: a takeover needs the lock
        $holder = \fopen($this->dir . '/.lock', 'c');
        $this->assertIsResource($holder);
        $this->assertTrue(\flock($holder, \LOCK_EX));
        $results = $this->dir . '.results';

        $started = \microtime(true);
        $pid = \pcntl_fork();
        if ($pid === 0) {
            try {
                $out = (new FileNonceStore($this->dir, 0, 200))->claim('k:n1', self::NOW + 181, self::NOW) ? 'W' : 'L';
            } catch (NonceStoreException) {
                $out = 'E';
            }
            \file_put_contents($results, $out);
            \posix_kill(\posix_getpid(), \SIGKILL);
        }
        $waited = $this->waitFor($pid, 5.0);
        \flock($holder, \LOCK_UN);
        \fclose($holder);

        $this->assertTrue($waited, 'the claim returned instead of waiting for the lock forever');
        $this->assertSame('E', (string) @\file_get_contents($results), 'refused as a store failure (503), not as a replay');
        $this->assertLessThan(3.0, \microtime(true) - $started);
        @\unlink($results);
    }

    public function testATakeoverThatFindsNoFileNeverRemovesAFreshClaim(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is needed to run two claimers.');
        }
        $proc = \proc_open([\PHP_BINARY, __DIR__ . '/fixtures/bridge-http/takeover-gap.php', $this->dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $out = (string) \stream_get_contents($pipes[1]) . (string) \stream_get_contents($pipes[2]);
        \proc_close($proc);

        $result = \json_decode(\trim($out), true);
        $this->assertIsArray($result, $out);
        $this->assertSame(1, (int) ($result['a'] ?? 0) + (int) ($result['b'] ?? 0), 'exactly one claimer wins: ' . $out);
    }

    public function testAFailedSweepDoesNotRefuseAClaimThatWasWritten(): void
    {
        \mkdir($this->dir . '/.lock'); // the lock cannot be opened: every sweep fails

        $this->assertTrue((new FileNonceStore($this->dir, 1))->claim('k:n1', self::NOW + 181, self::NOW), 'sweepEvery 1: a sweep runs after this claim');
        $this->assertFileExists($this->dir . '/' . \hash('sha256', 'k:n1'));
        $this->expectException(NonceStoreException::class);
        (new FileNonceStore($this->dir, 0))->sweep(self::NOW);
    }

    public function testAClaimPathThatCannotBeCreatedIsAStoreFailureNotAReplay(): void
    {
        \mkdir($this->dir . '/' . \hash('sha256', 'k:n1')); // not a claim file, and O_EXCL cannot create one

        $this->expectException(NonceStoreException::class);
        (new FileNonceStore($this->dir, 0))->claim('k:n1', self::NOW + 181, self::NOW);
    }

    private function waitFor(int $pid, float $seconds): bool
    {
        $until = \microtime(true) + $seconds;
        while (\microtime(true) < $until) {
            if (\pcntl_waitpid($pid, $status, \WNOHANG) === $pid) {
                return true;
            }
            \usleep(10_000);
        }
        \posix_kill($pid, \SIGKILL);
        \pcntl_waitpid($pid, $status);

        return false;
    }
}
