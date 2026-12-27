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

namespace Razy\Mailer;

/**
 * Text in the headers of a mail. They hold ASCII only, unless both mail servers agree on more (RFC 6532). So other text goes
 * as encoded words (RFC 2047), and the name of a file percent-encoded (RFC 2231). ASCII stays as it is.
 *
 * @internal
 */
final class HeaderText
{
    /** In these headers only the quoted names may change. The addresses stay. */
    private const ADDRESSES = ['from', 'sender', 'reply-to', 'return-path', 'to', 'cc', 'bcc'];

    /**
     * One header, without the line break at its end.
     *
     * @param string $value Addresses are written as `"name" <address>, "name" <address>`
     */
    public static function line(string $header, string $value, string $charset): string
    {
        if (self::isAscii($value)) {
            return $header . ': ' . $value;
        }
        if (!\in_array(\strtolower($header), self::ADDRESSES, true)) {
            return $header . ': ' . self::encodedWords($value, $charset);
        }
        $value = (string) \preg_replace_callback(
            '/"((?:[^"\\\]|\\\.)*)"/s',
            static fn (array $name): string => self::isAscii($name[1]) ? $name[0] : self::encodedWords(\stripslashes($name[1]), $charset),
            $value,
        );

        // A line for each address: a line of more than 998 characters is not allowed
        return $header . ': ' . \str_replace('>, ', ">,\r\n ", $value);
    }

    /**
     * One parameter of a header, such as `filename="report.pdf"`.
     */
    public static function parameter(string $name, string $value, string $charset): string
    {
        return self::isAscii($value) ? $name . '="' . $value . '"' : $name . '*=' . $charset . "''" . \rawurlencode($value);
    }

    /**
     * Nine characters in each word, so that no line gets longer than 76 characters, also behind the name of the header.
     */
    private static function encodedWords(string $text, string $charset): string
    {
        // No character may be cut in two, so text in another charset goes in one piece
        $parts = \strcasecmp($charset, 'utf-8') === 0 && \preg_match_all('/.{1,9}/us', $text, $found) ? $found[0] : [$text];

        return \implode("\r\n ", \array_map(static fn (string $part): string => '=?' . $charset . '?B?' . \base64_encode($part) . '?=', $parts));
    }

    private static function isAscii(string $text): bool
    {
        return !\preg_match('/[\x80-\xff]/', $text);
    }
}
