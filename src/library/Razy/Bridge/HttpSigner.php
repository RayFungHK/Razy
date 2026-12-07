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

use JsonException;

/**
 * R1: the caller side of the HTTP bridge, for a PHP client (other languages
 * follow docs/bridge-http.md and its test vectors).
 *
 * ```php
 * $body = HttpSigner::body('vendor/module', 'command', ['arg']);
 * $headers = HttpSigner::headers($key, 'POST', '/_razy/bridge', $body);
 * ```
 */
final class HttpSigner
{
    /**
     * The JSON body of a call.
     *
     * @param array<array-key, mixed> $args Positional list or named map
     *
     * @throws JsonException When $args cannot be encoded
     */
    public static function body(string $module, string $command, array $args = []): string
    {
        return \json_encode(['module' => $module, 'command' => $command, 'args' => $args], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * Content-Type and the four bridge headers for one request. Send the body
     * bytes exactly as signed; a new nonce is drawn for every call.
     *
     * @return array<string, string>
     */
    public static function headers(BridgeKey $key, string $method, string $path, string $body, ?int $timestamp = null, ?string $nonce = null): array
    {
        $timestamp ??= \time();
        $nonce ??= \bin2hex(\random_bytes(16));

        return [
            'Content-Type' => 'application/json',
            HttpVerifier::HEADER_KEY => $key->id,
            HttpVerifier::HEADER_TIMESTAMP => (string) $timestamp,
            HttpVerifier::HEADER_NONCE => $nonce,
            HttpVerifier::HEADER_SIGNATURE => $key->mac(HttpVerifier::canonical($method, $path, $key->id, $timestamp, $nonce, $body)),
        ];
    }
}
