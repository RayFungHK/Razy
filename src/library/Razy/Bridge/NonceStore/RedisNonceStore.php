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
 */
final class RedisNonceStore implements NonceStoreInterface
{
    public function __construct(private readonly Redis $redis, private readonly string $prefix = 'razy:bridge:nonce:')
    {
    }

    public function claim(string $id, int $expiresAt, int $now): bool
    {
        try {
            $set = $this->redis->set($this->prefix . \hash('sha256', $id), '1', ['nx', 'ex' => \max(1, $expiresAt - $now)]);
        } catch (Throwable $e) {
            throw new NonceStoreException('The Redis nonce store did not answer.', 0, $e);
        }

        return $set === true;
    }
}
