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
        if (\DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('File modes are POSIX only.');
        }
        (new FileNonceStore($this->dir, 0))->sweep(self::NOW);

        $this->assertSame(0o600, \fileperms($this->dir . '/.lock') & 0o777);
    }

    public function testAnExpiredClaimThatCannotBeRemovedIsAStoreFailureNotAReplay(): void
    {
        if (\DIRECTORY_SEPARATOR !== '/' || !\function_exists('pcntl_fork') || !\function_exists('posix_geteuid')) {
            $this->markTestSkipped('POSIX directory modes and pcntl are needed.');
        }
        $store = new FileNonceStore($this->dir, 0);
        $store->claim('k:n1', self::NOW - 500, self::NOW - 600);  // expired by NOW
        $store->sweep(self::NOW - 1000);                           // makes .lock; the claim is not expired yet then
        \chmod($this->dir . '/' . \hash('sha256', 'k:n1'), 0o644);
        \chmod($this->dir . '/.lock', 0o666);
        \chmod($this->dir, 0o555);                                 // readable, not writable: the claim cannot be unlinked
        [$parent, $child] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0) ?: [null, null];
        $this->assertIsResource($parent);

        $pid = \pcntl_fork();
        if ($pid === 0) {
            if (\posix_geteuid() === 0) { // root ignores directory modes: drop to nobody
                \posix_setgid(65534);
                \posix_setuid(65534);
            }
            try {
                $out = (new FileNonceStore($this->dir, 0, 1000))->claim('k:n1', self::NOW + 181, self::NOW) ? 'W' : 'L';
            } catch (NonceStoreException) {
                $out = 'E';
            }
            \fwrite($child, $out);
            \posix_kill(\posix_getpid(), \SIGKILL);
        }
        \pcntl_waitpid($pid, $status);
        \chmod($this->dir, 0o700);

        $this->assertSame('E', \fread($parent, 1), 'unlink failed: 503, not a replay (401) and not a win');
    }

    public function testAHeldLockMakesATakeoverFailClosedWithinItsLimit(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !\function_exists('posix_getpid')) {
            $this->markTestSkipped('pcntl and posix are needed to wait in another process.');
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
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !\function_exists('posix_getpid')) {
            $this->markTestSkipped('pcntl and posix are needed to run two claimers.');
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
