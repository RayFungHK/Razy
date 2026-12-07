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
 * R1: nonces in a PHP array, for tests and one long-lived worker process.
 *
 * It protects only the process that holds it: under FPM every request starts
 * empty. Bounded: when `$maxEntries` live nonces are held it refuses new ones
 * (fail closed) instead of growing without limit.
 */
final class ArrayNonceStore implements NonceStoreInterface
{
    /** @var array<string, int> id => expires at */
    private array $entries = [];

    public function __construct(private readonly int $maxEntries = 100_000)
    {
    }

    public function claim(string $id, int $expiresAt, int $now): bool
    {
        if (isset($this->entries[$id]) && $this->entries[$id] > $now) {
            return false;
        }
        if (\count($this->entries) >= $this->maxEntries) {
            $this->entries = \array_filter($this->entries, static fn (int $until): bool => $until > $now);
            if (\count($this->entries) >= $this->maxEntries) {
                throw new NonceStoreException('The in-memory nonce store is full.');
            }
        }
        $this->entries[$id] = $expiresAt;

        return true;
    }

    public function count(): int
    {
        return \count($this->entries);
    }
}
