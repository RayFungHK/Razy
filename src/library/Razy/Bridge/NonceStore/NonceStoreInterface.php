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

/**
 * R1: remembers which bridge nonces were used, so each signed request runs once.
 *
 * The store is shared by every process that answers the endpoint: an in-process
 * array only protects one long-lived worker, so FPM and multi-worker hosts use
 * {@see FileNonceStore} (one host) or {@see RedisNonceStore} (several hosts).
 */
interface NonceStoreInterface
{
    /**
     * Record $id until $expiresAt, atomically.
     *
     * @param string $id Key id and nonce, already validated by the verifier
     * @param int $expiresAt Unix time after which the id may be forgotten
     * @param int $now The verifier's clock
     *
     * @return bool True on first use; false when $id is already recorded and not expired
     *
     * @throws NonceStoreException When the store cannot answer (full, down, unwritable): the caller refuses the request
     */
    public function claim(string $id, int $expiresAt, int $now): bool;
}
