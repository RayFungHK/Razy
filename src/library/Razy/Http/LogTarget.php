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
 * A host is read the way parse_url() reads the URL, so userinfo with an
 * unencoded "/", "?" or "#" is not userinfo to it.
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
        $host = \parse_url($url, PHP_URL_HOST);

        // A name, an IPv4 address or a bracketed IPv6 address. Anything else (a
        // percent-encoded "@" for one) may be part of a malformed credential.
        return \is_string($host) && \preg_match('/^(?:[A-Za-z0-9._\-\x80-\xff]+|\[[0-9A-Fa-f:.]+\])$/D', $host) === 1
            ? $host
            : $fallback;
    }
}
