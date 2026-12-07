<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace Razy\Bridge\NonceStore;

use Redis;
use Throwable;

/**
 * R1: nonces in Redis, shared by every host: one `SET key 1 NX EX ttl` per claim,
 * which Redis runs atomically. Needs the phpredis extension and a connected
 * client; the key expires by itself, so the store needs no sweeping.
 *
 * The Redis instance must run `maxmemory-policy noeviction`: eviction is per
 * instance (a separate database is evicted with the rest, and `volatile-*`
 * policies evict these keys, which have a TTL), and an evicted live nonce lets
 * its request run again. A full noeviction server refuses the write: fail closed.
 */
final class RedisNonceStore implements NonceStoreInterface
{
    public function __construct(private readonly Redis $redis, private readonly string $prefix = 'razy:bridge:nonce:')
    {
    }

    public function claim(string $id, int $expiresAt, int $now): bool
    {
        try {
            $this->redis->clearLastError();
            $set = $this->redis->set($this->prefix . \hash('sha256', $id), '1', ['nx', 'ex' => \max(1, $expiresAt - $now)]);
            $error = $this->redis->getLastError();
        } catch (Throwable $e) {
            throw new NonceStoreException('The Redis nonce store did not answer.', 0, $e);
        }
        if ($set === true) {
            return true;
        }
        // false is "already set" only when the server reported no error; anything else is an outage (503), not a replay
        if ($set !== false || $error !== null) {
            throw new NonceStoreException('The Redis nonce store refused the claim.');
        }

        return false;
    }
}
