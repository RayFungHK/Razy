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

use SensitiveParameter;

/**
 * The one way a URL is named in an error, a warning or a log line: by its host.
 * Userinfo, path, query and fragment can each carry a credential.
 *
 * No host is named when an "@" follows the authority: with an unencoded "/",
 * "?" or "#" in the userinfo, parse_url() takes a part of the credential for
 * the host. A plain "@" in a path or query costs the host name, never a secret.
 *
 * @internal
 */
final class LogTarget
{
    /**
     * @param string $fallback Returned when the URL has no host that is safe to print
     */
    public static function host(#[SensitiveParameter] string $url, string $fallback = 'the request'): string
    {
        if (\preg_match('~^(?:[A-Za-z][A-Za-z0-9+.\-]*:)?//[^/?#]*+(?:[/?#][^@]*+)?$~D', $url) !== 1) {
            return $fallback;
        }

        $host = \parse_url($url, PHP_URL_HOST);

        // A name, an IPv4 address or a bracketed IPv6 address. Anything else (a
        // percent-encoded "@" for one) may be part of a malformed credential.
        return \is_string($host) && \preg_match('/^(?:[A-Za-z0-9._\-\x80-\xff]+|\[[0-9A-Fa-f:.]+\])$/D', $host) === 1
            ? $host
            : $fallback;
    }
}
