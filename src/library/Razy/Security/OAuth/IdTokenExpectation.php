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

use InvalidArgumentException;

/**
 * What one login attempt expects of its id_token. Every value comes from the
 * caller's own configuration or stored state, never from the token.
 *
 * A nonce is mandatory: pass it as sent (`withNonce()`), or the lower-case hex
 * SHA-256 of it when only the digest was stored (`withNonceHash()`). An empty
 * issuer, audience, nonce or claim value is refused here, so a missing setting
 * cannot turn a check into a match.
 */
final class IdTokenExpectation
{
    /**
     * @param array<mixed> $claims Checked here to be non-empty strings
     * @param array<mixed> $keyIssuerPlaceholders Checked here: non-empty string keys, string values
     */
    private function __construct(
        public readonly string $issuer,
        public readonly string $audience,
        public readonly string $nonceSha256,
        public readonly array $claims,
        public readonly array $keyIssuerPlaceholders,
        public readonly ?int $maxAgeSeconds,
    ) {
        if ($issuer === '' || $audience === '') {
            throw new InvalidArgumentException('The expected issuer and audience must not be empty.');
        }

        if (\preg_match('/^[a-f0-9]{64}$/D', $nonceSha256) !== 1) {
            throw new InvalidArgumentException('The expected nonce digest must be 64 lower-case hex characters.');
        }

        foreach ($claims as $value) {
            if (!\is_string($value) || $value === '') {
                throw new InvalidArgumentException('Every expected claim must be a non-empty string.');
            }
        }

        // Refused here: inside verify(), strtr() would only warn.
        foreach ($keyIssuerPlaceholders as $placeholder => $value) {
            if (!\is_string($placeholder) || $placeholder === '' || !\is_string($value)) {
                throw new InvalidArgumentException('Every key issuer placeholder must be a non-empty string with a string value.');
            }
        }

        if ($maxAgeSeconds !== null && $maxAgeSeconds < 1) {
            throw new InvalidArgumentException('The maximum token age must be at least 1 second.');
        }
    }

    /**
     * @param string $issuer Compared with `iss` byte for byte
     * @param string $audience Compared with `aud`, which must be one string (a list is refused)
     * @param string $nonce The nonce of the authorization request
     * @param array<string, string> $claims Further claims that must be exactly these strings (e.g. a directory id)
     * @param array<string, string> $keyIssuerPlaceholders Replacements applied to a key's `issuer` member before it
     *                                                     is compared with `$issuer`, for providers that publish a template
     * @param int|null $maxAgeSeconds When set, `iat` is required and may be at most this old (plus the skew)
     */
    public static function withNonce(string $issuer, string $audience, string $nonce, array $claims = [], array $keyIssuerPlaceholders = [], ?int $maxAgeSeconds = null): self
    {
        if ($nonce === '') {
            throw new InvalidArgumentException('The expected nonce must not be empty.');
        }

        return new self($issuer, $audience, \hash('sha256', $nonce), $claims, $keyIssuerPlaceholders, $maxAgeSeconds);
    }

    /**
     * The same as `withNonce()`, for a caller that stored only `hash('sha256', $nonce)`.
     *
     * @param array<string, string> $claims
     * @param array<string, string> $keyIssuerPlaceholders
     */
    public static function withNonceHash(string $issuer, string $audience, string $nonceSha256, array $claims = [], array $keyIssuerPlaceholders = [], ?int $maxAgeSeconds = null): self
    {
        return new self($issuer, $audience, $nonceSha256, $claims, $keyIssuerPlaceholders, $maxAgeSeconds);
    }
}
