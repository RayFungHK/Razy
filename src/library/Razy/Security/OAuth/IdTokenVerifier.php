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
use Razy\Exception\ConfigurationException;

/**
 * OpenID Connect id_token verification: RS256 signature against a JWKS, then
 * the claims. Needs ext-openssl.
 *
 * RS256 is the only algorithm and it is fixed here, not read from the token or
 * the key: `none`, HS* and every other `alg` are refused before any key is
 * looked at. `jku`, `jwk`, `x5u` and `x5c` in the header are never read. No
 * claim is read before the signature has passed.
 *
 * Checks, in order (the first failure is the reason): size and form, `alg`,
 * `crit` / `kid`, the key, the signature, `iss`, `aud`, the caller's exact
 * claims, `nonce`, `exp`, `nbf`, `iat`.
 *
 * Known limit: a JSON integer beyond PHP's int range is read as the string of
 * its digits. Such a number in `iss`, `aud`, `nonce` or an exact claim equals an
 * expected string of the same digits, and is returned as that string. It is
 * never accepted as a time.
 *
 * It proves the token only. Who the subject is, and whether they may sign in,
 * is the caller's decision; so are single use of `state` and `nonce`.
 *
 * ```php
 * $verifier = new IdTokenVerifier(new JwksCache($fetch, $cache, 'jwks.acme', 3600, 300), skewSeconds: 30);
 * $claims = $verifier->verify($idToken, IdTokenExpectation::withNonce($issuer, $clientId, $nonce));
 * ```
 */
final class IdTokenVerifier
{
    public const DEFAULT_SKEW = 60;

    public const MAX_SKEW = 300;

    public const DEFAULT_MAX_BYTES = 16384;

    private readonly Closure $clock;

    /**
     * @param int $skewSeconds Clock difference allowed on `exp`, `nbf` and `iat`: 0 to `MAX_SKEW`
     * @param (Closure(): int)|null $clock Unix seconds (default time())
     * @param int $maxBytes Largest token that is read
     */
    public function __construct(
        private readonly JwksCache $keys,
        private readonly int $skewSeconds = self::DEFAULT_SKEW,
        ?Closure $clock = null,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
        if ($skewSeconds < 0 || $skewSeconds > self::MAX_SKEW || $maxBytes < 1) {
            throw new InvalidArgumentException('The clock skew must be 0 to ' . self::MAX_SKEW . ' seconds and the size limit positive.');
        }

        if (!\function_exists('openssl_verify')) {
            throw new ConfigurationException('id_token verification needs ext-openssl.');
        }

        $this->clock = $clock ?? \time(...);
    }

    /**
     * @return array<string, mixed> The claims of a token that passed every check
     *
     * @throws IdTokenException With the reason of the first failed check
     */
    public function verify(string $idToken, IdTokenExpectation $expected): array
    {
        [$kid, $signed, $payload, $signature] = $this->open($idToken);

        $jwk = $this->keys->key($kid);
        $key = RsaPublicKey::fromJwk($jwk);

        if (\array_key_exists('issuer', $jwk)
            && (!\is_string($jwk['issuer']) || \strtr($jwk['issuer'], $expected->keyIssuerPlaceholders) !== $expected->issuer)) {
            throw new IdTokenException(IdTokenRefusal::BadKey);
        }

        // 1 is the only success: 0 is a bad signature, -1 and false are OpenSSL errors.
        if (\openssl_verify($signed, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new IdTokenException(IdTokenRefusal::BadSignature);
        }

        $claims = JoseCodec::object($payload) ?? throw new IdTokenException(IdTokenRefusal::Malformed);

        $this->checkBinding($claims, $expected);
        $this->checkTimes($claims, $expected);

        return $claims;
    }

    /**
     * Everything that is judged before a key is looked at.
     *
     * @return array{string, string, string, string} kid, signed bytes, payload JSON, signature
     */
    private function open(string $idToken): array
    {
        $parts = \strlen($idToken) <= $this->maxBytes ? \explode('.', $idToken) : [];

        if (\count($parts) !== 3) {
            throw new IdTokenException(IdTokenRefusal::Malformed);
        }

        [$headerJson, $payload, $signature] = \array_map(JoseCodec::decode(...), $parts);
        $header = $headerJson === null ? null : JoseCodec::object($headerJson);

        // An empty signature is left to the signature check; the other two must hold something.
        if ($header === null || $payload === null || $payload === '' || $signature === null) {
            throw new IdTokenException(IdTokenRefusal::Malformed);
        }

        if (($header['alg'] ?? null) !== 'RS256') {
            throw new IdTokenException(IdTokenRefusal::BadAlg);
        }

        $kid = $header['kid'] ?? null;

        // No critical extension is understood, so any `crit` refuses (RFC 7515 §4.1.11).
        if (\array_key_exists('crit', $header) || !\is_string($kid) || $kid === '') {
            throw new IdTokenException(IdTokenRefusal::Malformed);
        }

        return [$kid, $parts[0] . '.' . $parts[1], $payload, $signature];
    }

    /**
     * @param array<mixed> $claims
     */
    private function checkBinding(array $claims, IdTokenExpectation $expected): void
    {
        if (($claims['iss'] ?? null) !== $expected->issuer) {
            throw new IdTokenException(IdTokenRefusal::IssuerMismatch);
        }

        if (($claims['aud'] ?? null) !== $expected->audience) {
            throw new IdTokenException(IdTokenRefusal::AudienceMismatch);
        }

        foreach ($expected->claims as $name => $value) {
            if (($claims[$name] ?? null) !== $value) {
                throw new IdTokenException(IdTokenRefusal::ClaimMismatch, (string) $name);
            }
        }

        $nonce = $claims['nonce'] ?? null;

        if (!\is_string($nonce) || !\hash_equals($expected->nonceSha256, \hash('sha256', $nonce))) {
            throw new IdTokenException(IdTokenRefusal::NonceMismatch);
        }
    }

    /**
     * `exp` is required; `nbf` and `iat` are judged when present. The edges
     * are inclusive: `exp + skew == now` still passes.
     *
     * @param array<mixed> $claims
     */
    private function checkTimes(array $claims, IdTokenExpectation $expected): void
    {
        $now = ($this->clock)();
        $exp = $claims['exp'] ?? null;

        if (!\is_int($exp) || $exp < $now - $this->skewSeconds) {
            throw new IdTokenException(IdTokenRefusal::Expired);
        }

        foreach (['nbf', 'iat'] as $name) {
            if (\array_key_exists($name, $claims) && (!\is_int($claims[$name]) || $claims[$name] > $now + $this->skewSeconds)) {
                throw new IdTokenException(IdTokenRefusal::NotYetValid);
            }
        }

        $maxAge = $expected->maxAgeSeconds;

        if ($maxAge !== null && (!isset($claims['iat']) || $claims['iat'] < $now - $maxAge - $this->skewSeconds)) {
            throw new IdTokenException(IdTokenRefusal::Expired);
        }
    }
}
