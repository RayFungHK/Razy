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

namespace Razy\Http;

use CurlHandle;
use SensitiveParameter;

/**
 * Keeps a redirect from taking a request off HTTPS. Callers decide the opt-in;
 * this says what a request without it looks like.
 *
 * cURL: set CURLOPT_REDIR_PROTOCOLS to CURLPROTO_HTTPS, then ask refused().
 * The constant and the option exist on every supported PHP and libcurl.
 *
 * @internal
 */
final class RedirectPolicy
{
    /**
     * Whether the request leaves on HTTPS. For callers that also accept a plain
     * HTTP start URL: such a request has no HTTPS to be taken off.
     */
    public static function startsOnHttps(#[SensitiveParameter] string $url): bool
    {
        return \preg_match('~^https:~i', $url) === 1;
    }

    /**
     * After curl_exec(): the transfer stopped at a redirect whose protocol
     * CURLOPT_REDIR_PROTOCOLS does not list. A start URL with such a protocol
     * fails with the same number but no status.
     */
    public static function refused(CurlHandle $ch): bool
    {
        $status = (int) \curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return \curl_errno($ch) === CURLE_UNSUPPORTED_PROTOCOL && $status >= 300 && $status < 400;
    }

    /**
     * Context options for PHP's http wrapper. It cannot limit the protocol of a
     * redirect, so an https URL without the opt-in follows none, and the 3xx is
     * a failed read. `ignore_errors` is off there: with it on, the wrapper
     * returns the 3xx body when it hits the redirect limit.
     *
     * @param array<string, mixed> $options Context options to add to
     *
     * @return array<string, mixed>
     */
    public static function streamOptions(#[SensitiveParameter] string $url, bool $allowInsecure, array $options = []): array
    {
        if (!$allowInsecure && self::startsOnHttps($url)) {
            $options['http'] = ['max_redirects' => 1, 'ignore_errors' => false] + ($options['http'] ?? []);
        }

        return $options;
    }
}
