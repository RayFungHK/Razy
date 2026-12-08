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

namespace Razy\Bridge;

use Closure;
use Razy\Bridge\NonceStore\NonceStoreException;
use Razy\Bridge\NonceStore\NonceStoreInterface;
use Razy\Exception\ConfigurationException;

/**
 * R1: verifies one signed HTTP bridge request (protocol: docs/bridge-http.md).
 *
 * The signature is HMAC-SHA256, under the key the request names, of
 *
 *     RAZY-BRIDGE-HTTP-1 \n METHOD \n PATH \n KEY-ID \n TIMESTAMP \n NONCE \n hex(sha256(BODY))
 *
 * so the method, the path, the exact body bytes, the key, the time and the nonce
 * are all bound. Checks run cheapest first and the nonce is recorded last, only
 * for a request whose signature is valid: an unsigned caller cannot fill the
 * store. An unknown key id goes through the same clock and MAC work as a known
 * one before it is refused. Verifiers that share one nonce store must keep their
 * clocks within the skew of each other. Every header is matched against a strict pattern before use, so no
 * value can add a line to the signed text. Keys rotate by holding two (or more)
 * at once: a caller moves to the new id, then the old key is removed.
 */
final class HttpVerifier
{
    public const VERSION = 'RAZY-BRIDGE-HTTP-1';

    public const HEADER_KEY = 'X-Razy-Bridge-Key';

    public const HEADER_TIMESTAMP = 'X-Razy-Bridge-Timestamp';

    public const HEADER_NONCE = 'X-Razy-Bridge-Nonce';

    public const HEADER_SIGNATURE = 'X-Razy-Bridge-Signature';

    /** Default and largest accepted clock skew, in seconds */
    public const DEFAULT_SKEW = 60;

    public const MAX_SKEW = 300;

    private const TIMESTAMP_PATTERN = '/^(0|[1-9][0-9]{0,11})$/D';

    private const NONCE_PATTERN = '/^[A-Za-z0-9_-]{16,128}$/D';

    private const SIGNATURE_PATTERN = '/^[0-9a-f]{64}$/D';

    private const PATH_PATTERN = '/^\/[\x21-\x7e]{0,2047}$/D';

    /** @var array<string, BridgeKey> key id => key */
    private readonly array $keys;

    /** A random key no caller holds: an unknown key id is checked under it (equal cost) */
    private readonly BridgeKey $decoy;

    /** @var Closure(): int Unix seconds; read before the checks and again after the claim */
    private readonly Closure $clock;

    /**
     * @param list<BridgeKey> $keys Active keys (two during a rotation)
     * @param NonceStoreInterface $nonces Shared by every process that answers the endpoint
     * @param int $skewSeconds Largest |now - timestamp| accepted (1-300); the same on every verifier sharing $nonces
     * @param (Closure(): int)|null $clock Unix seconds (default time())
     *
     * @throws ConfigurationException On no key, a repeated key id or a skew outside 1-300
     */
    public function __construct(array $keys, private readonly NonceStoreInterface $nonces, private readonly int $skewSeconds = self::DEFAULT_SKEW, ?Closure $clock = null)
    {
        $this->clock = $clock ?? \time(...);
        $byId = [];
        foreach ($keys as $key) {
            if (isset($byId[$key->id])) {
                throw new ConfigurationException('Bridge key id "' . $key->id . '" is listed twice.');
            }
            $byId[$key->id] = $key;
        }
        if ($byId === []) {
            throw new ConfigurationException('The HTTP bridge needs at least one key; it has no unsigned mode.');
        }
        if ($skewSeconds < 1 || $skewSeconds > self::MAX_SKEW) {
            throw new ConfigurationException('The bridge clock skew must be 1-' . self::MAX_SKEW . ' seconds.');
        }
        $this->keys = $byId;
        $this->decoy = new BridgeKey('decoy', \random_bytes(BridgeKey::MIN_SECRET_BYTES), 'decoy', []);
    }

    /**
     * The text the signature covers. Every part must already match its pattern.
     */
    public static function canonical(string $method, string $path, string $keyId, int $timestamp, string $nonce, string $body): string
    {
        return \implode("\n", [self::VERSION, $method, $path, $keyId, (string) $timestamp, $nonce, \hash('sha256', $body)]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{0: string, 1: int, 2: string, 3: string} key id, timestamp, nonce, signature
     *
     * @throws BridgeRejection When a header is missing or does not match its pattern
     */
    private static function parseHeaders(string $path, array $headers): array
    {
        [$keyId, $timestamp, $nonce, $signature] = \array_map(
            static fn (string $name): string => \is_string($headers[$name] ?? null) ? $headers[$name] : '',
            [self::HEADER_KEY, self::HEADER_TIMESTAMP, self::HEADER_NONCE, self::HEADER_SIGNATURE],
        );
        $valid = \preg_match(BridgeKey::ID_PATTERN, $keyId)
            && \preg_match(self::TIMESTAMP_PATTERN, $timestamp)
            && \preg_match(self::NONCE_PATTERN, $nonce)
            && \preg_match(self::SIGNATURE_PATTERN, $signature)
            && \preg_match(self::PATH_PATTERN, $path);
        if (!$valid) {
            throw new BridgeRejection(BridgeRejection::MALFORMED);
        }

        return [$keyId, (int) $timestamp, $nonce, $signature];
    }

    /**
     * R1b: this verifier's clock, in Unix seconds (the `now` of the built-in ping).
     */
    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * Verify a request and use up its nonce.
     *
     * @param string $method Upper-case request method
     * @param string $path Request path as sent, without the query string
     * @param array<string, string> $headers The four bridge headers, by their canonical names
     * @param string $body Raw body bytes
     * @param int|null $now Fixed Unix seconds for every check (tests); null reads the clock, and reads it again after the claim
     *
     * @return BridgeKey The key that signed the request
     *
     * @throws BridgeRejection On any failed check
     */
    public function verify(string $method, string $path, array $headers, string $body, ?int $now = null): BridgeKey
    {
        $fixedClock = $now !== null;
        $now ??= ($this->clock)();
        [$keyId, $timestamp, $nonce, $signature] = self::parseHeaders($path, $headers);
        $key = $this->keys[$keyId] ?? null;
        if (\abs($now - $timestamp) > $this->skewSeconds) {
            throw new BridgeRejection(BridgeRejection::SKEW, $key === null ? '' : $keyId);
        }
        // an unknown key id is checked under a throwaway key, so it costs what a bad signature costs
        $expected = ($key ?? $this->decoy)->mac(self::canonical($method, $path, $keyId, $timestamp, $nonce, $body));
        $matches = \hash_equals($expected, $signature);
        if ($key === null) {
            throw new BridgeRejection(BridgeRejection::UNKNOWN_KEY);
        }
        if (!$matches) {
            throw new BridgeRejection(BridgeRejection::SIGNATURE, $keyId);
        }
        $this->useNonce($keyId, $nonce, $timestamp, $now);
        // a verifier that stalled (store lock, GC, a long body) must not accept a timestamp that left the window
        if (!$fixedClock && \abs(($this->clock)() - $timestamp) > $this->skewSeconds) {
            throw new BridgeRejection(BridgeRejection::SKEW, $keyId);
        }

        return $key;
    }

    /**
     * Record the nonce until its timestamp has left the window on every verifier whose clock is within the skew of
     * this one (timestamp + 2 x skew + 1); a second use is refused.
     *
     * @throws BridgeRejection On reuse, or when the store cannot answer (fail closed)
     */
    private function useNonce(string $keyId, string $nonce, int $timestamp, int $now): void
    {
        try {
            $first = $this->nonces->claim($keyId . ':' . $nonce, $timestamp + 2 * $this->skewSeconds + 1, $now);
        } catch (NonceStoreException) {
            throw new BridgeRejection(BridgeRejection::STORE, $keyId);
        }
        if (!$first) {
            throw new BridgeRejection(BridgeRejection::REPLAY, $keyId);
        }
    }
}
