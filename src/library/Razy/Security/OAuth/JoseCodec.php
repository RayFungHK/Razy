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

use stdClass;

/**
 * Strict reading of the two encodings a JWS and a JWKS are made of.
 *
 * @internal Used by `IdTokenVerifier`, `JwksCache` and `RsaPublicKey`; not a published surface.
 */
final class JoseCodec
{
    private const JSON_DEPTH = 32;

    /**
     * Unpadded base64url in its one canonical spelling, or null. Padding, the
     * `+/` alphabet, white space and stray trailing bits are all refused.
     */
    public static function decode(string $encoded): ?string
    {
        $bytes = \base64_decode(\strtr($encoded, '-_', '+/'), true);

        return $bytes !== false && StateSigner::b64url($bytes) === $encoded ? $bytes : null;
    }

    /**
     * A JSON text whose top level is an object, as an array, or null.
     *
     * @return array<mixed>|null
     */
    public static function object(string $json): ?array
    {
        // Integers beyond PHP's range become digit strings (not rounded floats): no time
        // check accepts one. A string check can match it, see `IdTokenVerifier`.
        if (!\json_decode($json, false, self::JSON_DEPTH, JSON_BIGINT_AS_STRING) instanceof stdClass) {
            return null;
        }

        return \json_decode($json, true, self::JSON_DEPTH, JSON_BIGINT_AS_STRING);
    }
}
