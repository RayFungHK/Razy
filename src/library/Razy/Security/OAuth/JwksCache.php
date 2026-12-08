<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Security\OAuth;

use Closure;
use InvalidArgumentException;
use Razy\Cache\CacheInterface;
use Throwable;

/**
 * A provider's JSON Web Key Set: fetched by the caller's fetcher, kept for a
 * TTL, read by `kid`.
 *
 * The fetcher is the only door to the network. It returns the body of the JWKS
 * document and throws on any failure; the URL, TLS, redirects, timeouts and the
 * status code are its business. Build the URL from configuration, never from
 * anything in a token.
 *
 * - No entry, or an entry at its TTL: fetch. Keys past their TTL are never used,
 *   so a withdrawn key is trusted for at most the TTL.
 * - A `kid` that a still-good entry lacks: fetch once more (key rotation), only
 *   when the entry is at least the cool-down old. Never two fetches per call.
 * - A failed fetch, or a document with no key id or a repeated one, refuses with
 *   `KeysUnavailable` and leaves the entry as it was.
 *
 * Known limit: there is no back-off. The cool-down counts from the last stored
 * fetch, so while the provider is down each call that needs a fetch makes one,
 * and so does every call when the cache does not keep what it is given
 * (`set()` returning false is ignored). A cool-down of 0 lets every unknown
 * `kid` refetch. Where clients hand in tokens themselves, rate-limit them.
 *
 * The entry is `['keys' => <JSON text>, 'fetched_at' => <unix seconds>]` under
 * the caller's key, so every worker that shares the cache shares the keys.
 * Whoever can write that cache decides which signatures pass. A cache that
 * throws is not a refusal: the exception reaches the caller.
 *
 * Two workers that refresh the same expired entry are not ordered: the cache
 * has no compare-and-set, so an older fetch that finishes last can replace a
 * newer key set. The effect is bounded by the TTL: a rotated `kid` can be refused
 * (`UnknownKey`) until the cooldown, and a withdrawn key can pass again until the
 * restored snapshot's own TTL ends. A signature and the claims are still checked.
 */
final class JwksCache
{
    public const MAX_TTL = 86400;

    public const DEFAULT_MAX_BYTES = 262144;

    private readonly Closure $clock;

    /**
     * @param Closure(): mixed $fetcher Returns the JWKS document as a string, throws on failure; any other value refuses
     * @param string $cacheKey One per key set (per provider and directory), legal for the cache adapter
     * @param int $ttlSeconds 1 to `MAX_TTL`
     * @param int $cooldownSeconds Least age of an entry before an unknown `kid` may refetch it
     * @param (Closure(): int)|null $clock Unix seconds (default time())
     * @param int $maxBytes Largest document that is read
     */
    public function __construct(
        private readonly Closure $fetcher,
        private readonly CacheInterface $cache,
        private readonly string $cacheKey,
        private readonly int $ttlSeconds,
        private readonly int $cooldownSeconds,
        ?Closure $clock = null,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
        if ($cacheKey === '' || $maxBytes < 1) {
            throw new InvalidArgumentException('A key set needs a cache key and a positive size limit.');
        }

        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL || $cooldownSeconds < 0) {
            throw new InvalidArgumentException('A key set TTL must be 1 to ' . self::MAX_TTL . ' seconds, its cool-down 0 or more.');
        }

        $this->clock = $clock ?? \time(...);
    }

    /**
     * @return array<mixed> The JWK that carries this `kid`, not yet judged
     *
     * @throws IdTokenException `UnknownKey` or `KeysUnavailable`
     */
    public function key(string $kid): array
    {
        $now = ($this->clock)();
        $entry = $this->cache->get($this->cacheKey);
        $keys = null;
        $age = 0;

        if (\is_array($entry) && \is_string($entry['keys'] ?? null) && \is_int($entry['fetched_at'] ?? null)) {
            $age = $now - $entry['fetched_at'];
            // A stamp from the future is not trusted to be fresh.
            $keys = $age >= 0 && $age < $this->ttlSeconds ? $this->parse($entry['keys']) : null;
        }

        if ($keys === null || (!isset($keys[$kid]) && $age >= $this->cooldownSeconds)) {
            $keys = $this->refresh($now);
        }

        return $keys[$kid] ?? throw new IdTokenException(IdTokenRefusal::UnknownKey);
    }

    /**
     * @return array<array<mixed>> Keys by `kid`
     */
    private function refresh(int $now): array
    {
        try {
            $document = ($this->fetcher)();
        } catch (Throwable $e) {
            throw new IdTokenException(IdTokenRefusal::KeysUnavailable, previous: $e);
        }

        $keys = \is_string($document) ? $this->parse($document) : null;

        if ($keys === null) {
            throw new IdTokenException(IdTokenRefusal::KeysUnavailable);
        }

        $this->cache->set($this->cacheKey, ['keys' => $document, 'fetched_at' => $now], $this->ttlSeconds);

        return $keys;
    }

    /**
     * Keys by `kid`, or null when the text is not a usable key set. A key
     * without a `kid` cannot be selected and is left out.
     *
     * @return array<array<mixed>>|null
     */
    private function parse(string $document): ?array
    {
        $set = \strlen($document) <= $this->maxBytes ? JoseCodec::object($document) : null;

        // `keys` must be a JSON array. Only the object decode tells: as arrays,
        // {"0": ...} and [...] look the same.
        if ($set === null || !\is_array(\json_decode($document)->keys ?? null)) {
            return null;
        }

        $keys = [];

        foreach ($set['keys'] as $jwk) {
            if (!\is_array($jwk)) {
                return null;
            }

            $kid = $jwk['kid'] ?? null;

            if (!\is_string($kid) || $kid === '') {
                continue;
            }

            if (isset($keys[$kid])) {
                return null;
            }

            $keys[$kid] = $jwk;
        }

        return $keys === [] ? null : $keys;
    }
}
