<?php

/**
 * R1: the bridge nonce stores. Each one must say "first use" exactly once per id
 * while the id is live, forget it after it expires, and fail closed (throw) when
 * it cannot answer, so the verifier refuses rather than runs unchecked.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Bridge\NonceStore\FileNonceStore;
use Razy\Bridge\NonceStore\NonceStoreException;
use Razy\Bridge\NonceStore\RedisNonceStore;
use Razy\Exception\ConfigurationException;
use Redis;
use RedisException;
use Throwable;

#[CoversClass(ArrayNonceStore::class)]
#[CoversClass(FileNonceStore::class)]
#[CoversClass(RedisNonceStore::class)]
final class BridgeNonceStoreTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/razy-bridge-nonce-' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        BridgeHttpFixture::removeDir($this->dir); // claim files and the store's .lock
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function testArrayStoreClaimsOnceUntilExpiry(): void
    {
        $store = new ArrayNonceStore();

        $this->assertTrue($store->claim('k:n1', self::NOW + 121, self::NOW));
        $this->assertFalse($store->claim('k:n1', self::NOW + 121, self::NOW + 120));
        $this->assertTrue($store->claim('k:n2', self::NOW + 121, self::NOW), 'another id is independent');
        $this->assertTrue($store->claim('k:n1', self::NOW + 300, self::NOW + 121), 'an expired id may be used again');
    }

    public function testArrayStoreIsBoundedAndFailsClosedWhenFull(): void
    {
        $store = new ArrayNonceStore(2);
        $store->claim('a', self::NOW + 10, self::NOW);
        $store->claim('b', self::NOW + 100, self::NOW);

        $this->assertTrue($store->claim('c', self::NOW + 100, self::NOW + 10), 'an expired entry is pruned to make room');
        $this->assertSame(2, $store->count());
        $this->expectException(NonceStoreException::class);
        $store->claim('d', self::NOW + 100, self::NOW + 10);
    }

    public function testFileStoreClaimsOnceAcrossInstances(): void
    {
        $first = new FileNonceStore($this->dir, 0);
        $second = new FileNonceStore($this->dir, 0);

        $this->assertTrue($first->claim('k:n1', self::NOW + 121, self::NOW));
        $this->assertFalse($second->claim('k:n1', self::NOW + 121, self::NOW + 5), 'another process sees the claim');
        $this->assertTrue($second->claim('k:n1', self::NOW + 400, self::NOW + 121), 'an expired claim is taken over');
        $this->assertFalse($first->claim('k:n1', self::NOW + 400, self::NOW + 122));
        $this->assertCount(1, \glob($this->dir . '/*') ?: [], 'one file per id, named by hash only');
        $this->assertStringNotContainsString('n1', (string) \implode('', \glob($this->dir . '/*') ?: []));
    }

    public function testFileStoreTreatsAClaimBeingWrittenAsUsed(): void
    {
        \touch($this->dir . '/' . \hash('sha256', 'k:n1'));

        $this->assertFalse((new FileNonceStore($this->dir, 0))->claim('k:n1', self::NOW + 121, self::NOW + 999));
    }

    public function testFileStoreSweepRemovesOnlyExpiredClaims(): void
    {
        $store = new FileNonceStore($this->dir, 0);
        $store->claim('old', self::NOW + 10, self::NOW);
        $store->claim('live', self::NOW + 500, self::NOW);
        \touch($this->dir . '/' . \hash('sha256', 'in-flight'), self::NOW);
        \file_put_contents($this->dir . '/' . \hash('sha256', 'cut-short-old'), '18000');
        \touch($this->dir . '/' . \hash('sha256', 'cut-short-old'), self::NOW - FileNonceStore::STALE_SECONDS - 1);

        $this->assertSame(2, $store->sweep(self::NOW + 11), 'the expired claim and the malformed file older than any window');
        $this->assertCount(2, \glob($this->dir . '/*') ?: [], 'the live claim and the fresh in-flight file stay');
        $this->assertFalse($store->claim('live', self::NOW + 500, self::NOW + 11));
    }

    public function testFileStoreThatCannotWriteFailsClosed(): void
    {
        \mkdir($this->dir . '/gone');
        $store = new FileNonceStore($this->dir . '/gone', 0);
        \rmdir($this->dir . '/gone');

        $this->expectException(NonceStoreException::class);
        $store->claim('k:n1', self::NOW + 121, self::NOW);
    }

    public function testFileStoreRefusesADirectoryThatIsNotAnAbsoluteExistingOne(): void
    {
        $cases = [
            'empty' => '', 'relative (existing)' => \basename($this->dir), 'missing' => $this->dir . '/missing', 'root' => '/',
            'root via dots' => $this->dir . '/../../../../../../../..',
        ];
        if (\DIRECTORY_SEPARATOR === '/') { // the mode check is POSIX only, as in the store
            \mkdir($this->dir . '/open', 0o700);
            \chmod($this->dir . '/open', 0o777);
            $cases['world-writable'] = $this->dir . '/open';
        }
        $cwd = (string) \getcwd();
        \chdir(\dirname($this->dir));
        try {
            foreach ($cases as $label => $dir) {
                $this->assertRefused($label, static fn () => new FileNonceStore($dir));
            }
        } finally {
            \chdir($cwd);
        }
        $this->assertRefused('no lock wait', fn () => new FileNonceStore($this->dir, 0, 0));
        $this->assertRefused('a lock wait over a minute', fn () => new FileNonceStore($this->dir, 0, 60_001));
    }

    public function testFileStoreReadsACutShortOrEmptyClaimAsUsedForever(): void
    {
        $store = new FileNonceStore($this->dir, 0);
        foreach (['k:cut' => '18000', 'k:empty' => '', 'k:no-newline' => (string) (self::NOW - 999), 'k:junk' => "12\n34\n"] as $id => $content) {
            \file_put_contents($this->dir . '/' . \hash('sha256', $id), $content);
            $this->assertFalse($store->claim($id, self::NOW + 121, self::NOW + 100_000), "{$id} must stay used");
        }
    }

    public function testFileStoreWritesTheExpiryLineAndAPrivateMode(): void
    {
        (new FileNonceStore($this->dir, 0))->claim('k:n1', self::NOW + 121, self::NOW);
        $file = $this->dir . '/' . \hash('sha256', 'k:n1');

        $this->assertSame((self::NOW + 121) . "\n", \file_get_contents($file));
        if (\DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0o600, \fileperms($file) & 0o777);
        }
    }

    public function testFileStoreShortWriteThrowsAndLeavesTheNonceUsed(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_setrlimit')) {
            $this->markTestSkipped('pcntl and posix are needed to cap the file size in a child process.');
        }
        $results = $this->dir . '.results';
        $pid = \pcntl_fork();
        if ($pid === 0) {
            // the claim line is 11 bytes; a 5-byte file size limit cuts it short (EFBIG instead of SIGXFSZ)
            \pcntl_signal(\SIGXFSZ, \SIG_IGN);
            \posix_setrlimit(\POSIX_RLIMIT_FSIZE, 5, 5);
            try {
                $out = (new FileNonceStore($this->dir, 0))->claim('k:n1', self::NOW + 121, self::NOW) ? 'W' : 'L';
            } catch (NonceStoreException) {
                $out = 'E';
            } catch (Throwable) {
                $out = 'X';
            }
            @\file_put_contents($results, $out);
            \posix_kill(\posix_getpid(), \SIGKILL);
        }
        \pcntl_waitpid($pid, $status);

        $this->assertSame('E', @\file_get_contents($results), 'the claim that could not be written is refused');
        @\unlink($results);
        $this->assertSame('18000', \file_get_contents($this->dir . '/' . \hash('sha256', 'k:n1')));
        $this->assertFalse((new FileNonceStore($this->dir, 0))->claim('k:n1', self::NOW + 121, self::NOW + 100_000), 'and the nonce stays used');
    }

    public function testFileStoreTakeoverOfAnExpiredClaimHasOneWinnerUnderConcurrency(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are needed to race processes.');
        }
        $multi = [];
        for ($round = 0; $round < 150; ++$round) {
            $id = 'k:reuse' . $round;
            $this->assertTrue((new FileNonceStore($this->dir, 0))->claim($id, self::NOW - 500, self::NOW - 600), 'an earlier claim, expired by now');
            $winners = $this->race($id, 12);
            if ($winners !== 1) {
                $multi[$round] = $winners;
            }
        }
        $this->assertSame([], $multi, 'rounds (=> winners) where the expired claim did not have exactly one new winner');
    }

    public function testRedisStoreUsesSetNxWithTheRemainingTtl(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis is not loaded.');
        }
        $redis = $this->createMock(Redis::class);
        $redis->expects($this->exactly(2))->method('set')
            ->with('p:' . \hash('sha256', 'k:n1'), '1', ['nx', 'ex' => 121])
            ->willReturnOnConsecutiveCalls(true, false);
        $store = new RedisNonceStore($redis, 'p:');

        $this->assertTrue($store->claim('k:n1', self::NOW + 121, self::NOW));
        $this->assertFalse($store->claim('k:n1', self::NOW + 121, self::NOW));
    }

    public function testRedisFalseWithAServerErrorIsAnOutageNotAReplay(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis is not loaded.');
        }
        $redis = $this->createMock(Redis::class);
        $redis->method('set')->willReturn(false);
        $redis->method('getLastError')->willReturn('OOM command not allowed');

        $this->expectException(NonceStoreException::class);
        (new RedisNonceStore($redis))->claim('k:n1', self::NOW + 121, self::NOW);
    }

    public function testRedisAnswerThatIsNeitherTrueNorFalseIsAnOutage(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis is not loaded.');
        }
        $redis = $this->createMock(Redis::class);
        $redis->method('set')->willReturn('QUEUED');
        $redis->method('getLastError')->willReturn(null);

        $this->expectException(NonceStoreException::class);
        (new RedisNonceStore($redis))->claim('k:n1', self::NOW + 121, self::NOW);
    }

    public function testRedisStoreThatThrowsFailsClosed(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis is not loaded.');
        }
        $redis = $this->createStub(Redis::class);
        $redis->method('set')->willThrowException(new RedisException('gone'));

        $this->expectException(NonceStoreException::class);
        (new RedisNonceStore($redis))->claim('k:n1', self::NOW + 121, self::NOW);
    }

    public function testRedisStoreAgainstARealServer(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis is not loaded.');
        }
        // same server settings as RedisAdapterTest: REDIS_HOST / REDIS_PORT, skipped when nothing answers
        $host = \getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int) (\getenv('REDIS_PORT') ?: 6379);
        $redis = new Redis();
        try {
            if (!@$redis->connect($host, $port, 1.0)) {
                $this->markTestSkipped("Cannot connect to Redis at {$host}:{$port}.");
            }
        } catch (RedisException $e) {
            $this->markTestSkipped('Redis connection failed: ' . $e->getMessage());
        }
        $id = 'k:' . \bin2hex(\random_bytes(8));
        $store = new RedisNonceStore($redis, 'razy-test:bridge:');
        $now = \time();

        $this->assertTrue($store->claim($id, $now + 5, $now));
        $this->assertFalse($store->claim($id, $now + 5, $now));
        $this->assertGreaterThan(0, $redis->ttl('razy-test:bridge:' . \hash('sha256', $id)));
        $redis->del('razy-test:bridge:' . \hash('sha256', $id));
    }

    /**
     * Fork $procs processes that claim $id at the same instant; count the winners.
     */
    private function race(string $id, int $procs): int
    {
        $results = $this->dir . '.results';
        @\unlink($results);
        $start = \microtime(true) + 0.02;
        $pids = [];
        for ($i = 0; $i < $procs; ++$i) {
            $pid = \pcntl_fork();
            if ($pid === 0) {
                $store = new FileNonceStore($this->dir, 0);
                while (\microtime(true) < $start) {
                }
                try {
                    $out = $store->claim($id, self::NOW + 181, self::NOW) ? 'W' : 'L';
                } catch (Throwable) {
                    $out = 'E';
                }
                \file_put_contents($results, $out, \FILE_APPEND | \LOCK_EX);
                \posix_kill(\posix_getpid(), \SIGKILL); // no PHPUnit shutdown in the child
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            \pcntl_waitpid($pid, $status);
        }
        $out = (string) @\file_get_contents($results);
        @\unlink($results);
        $this->assertSame($procs, \strlen($out), 'every process answered');

        return \substr_count($out, 'W');
    }

    private function assertRefused(string $label, callable $build): void
    {
        try {
            $build();
            $this->fail("{$label} must be refused");
        } catch (ConfigurationException) {
            $this->addToAssertionCount(1);
        }
    }
}
