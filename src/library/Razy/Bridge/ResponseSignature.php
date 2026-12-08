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

use Razy\Http\Response;

/**
 * R1c: the signature of an HTTP bridge answer (docs/bridge-http.md, "Response signature").
 *
 * The endpoint signs every answer to a request the verifier accepted, under the
 * key that signed that request, over
 *
 *     RAZY-BRIDGE-HTTP-1-RESPONSE \n KEY-ID \n NONCE \n REQUEST-SIGNATURE \n STATUS \n hex(sha256(BODY))
 *
 * The first line is not the request's `RAZY-BRIDGE-HTTP-1` (and there are six
 * lines, not seven), so a request signature never verifies as an answer
 * signature, or the other way round. The request's signature covers its method,
 * path, timestamp and body, so the answer is bound to that one request. An answer
 * given before a key was proved carries no signature; a client treats an answer
 * without a valid one as untrusted (outcome unknown).
 */
final class ResponseSignature
{
    public const VERSION = 'RAZY-BRIDGE-HTTP-1-RESPONSE';

    public const HEADER = 'X-Razy-Bridge-Response-Signature';

    private const PATTERN = '/^[0-9a-f]{64}$/D';

    /**
     * The text the signature covers. The request parts must already have matched their patterns.
     */
    public static function canonical(string $keyId, string $nonce, string $requestSignature, int $status, string $body): string
    {
        return \implode("\n", [self::VERSION, $keyId, $nonce, $requestSignature, (string) $status, \hash('sha256', $body)]);
    }

    /**
     * $response with the signature header added, for the request sent with $requestHeaders and accepted under $key.
     *
     * @internal HttpEndpoint::handle(), after the verifier accepted the request
     *
     * @param array<string, string> $requestHeaders The request's bridge headers, as verified
     */
    public static function sign(Response $response, BridgeKey $key, array $requestHeaders): Response
    {
        $signature = $key->mac(self::canonical(
            $key->id,
            $requestHeaders[HttpVerifier::HEADER_NONCE] ?? '',
            $requestHeaders[HttpVerifier::HEADER_SIGNATURE] ?? '',
            $response->getStatus(),
            $response->getBody(),
        ));

        return new Response($response->getStatus(), $response->getBody(), [...$response->getHeaders(), self::HEADER => $signature]);
    }

    /**
     * For a client: whether an answer was signed under $key for the request sent with $requestHeaders. Pass the
     * status and the exact body bytes received (chunking and any Content-Encoding removed). False for a missing or
     * malformed signature: that answer is untrusted, its outcome unknown. Constant-time.
     *
     * @param array<string, string> $requestHeaders The headers HttpSigner::headers() gave for the request
     */
    public static function verify(BridgeKey $key, array $requestHeaders, int $status, string $body, ?string $signature): bool
    {
        if ($signature === null || !\preg_match(self::PATTERN, $signature)) {
            return false;
        }
        $expected = $key->mac(self::canonical(
            $key->id,
            $requestHeaders[HttpVerifier::HEADER_NONCE] ?? '',
            $requestHeaders[HttpVerifier::HEADER_SIGNATURE] ?? '',
            $status,
            $body,
        ));

        return \hash_equals($expected, $signature);
    }
}
