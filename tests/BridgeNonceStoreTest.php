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
use Redis;
use RedisException;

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
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            \unlink($file);
        }
        if (\is_dir($this->dir)) {
            \rmdir($this->dir);
        }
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
        \touch($this->dir . '/' . \hash('sha256', 'in-flight'));

        $this->assertSame(1, $store->sweep(self::NOW + 11));
        $this->assertCount(2, \glob($this->dir . '/*') ?: []);
        $this->assertFalse($store->claim('live', self::NOW + 500, self::NOW + 11));
    }

    public function testFileStoreThatCannotWriteFailsClosed(): void
    {
        $this->expectException(NonceStoreException::class);

        (new FileNonceStore($this->dir . '/missing', 0))->claim('k:n1', self::NOW + 121, self::NOW);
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
}
