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

use OpenSSLAsymmetricKey;

/**
 * An RFC 7517 RSA signature key as an OpenSSL public key. Only `n` and `e` are
 * read: `x5c`, `x5u` and private members are ignored.
 *
 * @internal Used by `IdTokenVerifier`; not a published surface.
 */
final class RsaPublicKey
{
    private const MIN_BITS = 2048;

    private const MAX_BITS = 16384;

    private const MAX_EXPONENT_BYTES = 8;

    /** AlgorithmIdentifier { rsaEncryption, NULL } in DER */
    private const ALGORITHM_ID = '300d06092a864886f70d0101010500';

    /**
     * @param array<mixed> $jwk
     *
     * @throws IdTokenException `BadKey` for anything that may not verify an RS256 signature
     */
    public static function fromJwk(array $jwk): OpenSSLAsymmetricKey
    {
        if (($jwk['kty'] ?? null) !== 'RSA'
            || (\array_key_exists('use', $jwk) && $jwk['use'] !== 'sig')
            || (\array_key_exists('alg', $jwk) && $jwk['alg'] !== 'RS256')) {
            throw new IdTokenException(IdTokenRefusal::BadKey);
        }

        $modulus = self::integer($jwk['n'] ?? null);
        $exponent = self::integer($jwk['e'] ?? null);

        $bits = (\strlen($modulus) - 1) * 8 + \strlen(\decbin(\ord($modulus[0])));

        if ($bits < self::MIN_BITS || $bits > self::MAX_BITS) {
            throw new IdTokenException(IdTokenRefusal::BadKey);
        }

        // e = 1 makes every padded digest its own "signature"; an even e is no RSA key.
        if ($exponent === "\x01" || (\ord($exponent[-1]) & 1) === 0 || \strlen($exponent) > self::MAX_EXPONENT_BYTES) {
            throw new IdTokenException(IdTokenRefusal::BadKey);
        }

        $key = \openssl_pkey_get_public(self::pem($modulus, $exponent));

        if ($key === false) {
            throw new IdTokenException(IdTokenRefusal::BadKey);
        }

        return $key;
    }

    /** A positive big-endian integer without leading zero bytes */
    private static function integer(mixed $encoded): string
    {
        $bytes = \is_string($encoded) ? JoseCodec::decode($encoded) : null;
        $bytes = \ltrim($bytes ?? '', "\x00");

        if ($bytes === '') {
            throw new IdTokenException(IdTokenRefusal::BadKey);
        }

        return $bytes;
    }

    /** SubjectPublicKeyInfo, PEM */
    private static function pem(string $modulus, string $exponent): string
    {
        $rsa = self::tlv("\x30", self::derInteger($modulus) . self::derInteger($exponent));
        $info = self::tlv("\x30", \hex2bin(self::ALGORITHM_ID) . self::tlv("\x03", "\x00" . $rsa));

        return "-----BEGIN PUBLIC KEY-----\n" . \chunk_split(\base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derInteger(string $bytes): string
    {
        // A set high bit would read as a negative number.
        return self::tlv("\x02", (\ord($bytes[0]) & 0x80) !== 0 ? "\x00" . $bytes : $bytes);
    }

    private static function tlv(string $tag, string $value): string
    {
        $length = \strlen($value);

        if ($length < 128) {
            return $tag . \chr($length) . $value;
        }

        $octets = \ltrim(\pack('N', $length), "\x00");

        return $tag . \chr(0x80 | \strlen($octets)) . $octets . $value;
    }
}
