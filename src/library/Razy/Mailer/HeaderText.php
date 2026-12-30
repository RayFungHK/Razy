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
    /** In these headers only the names may change. The addresses stay. */
    private const ADDRESSES = ['from', 'sender', 'reply-to', 'return-path', 'to', 'cc', 'bcc'];

    /**
     * One header, without the line break at its end.
     *
     * @param string $value Addresses are written as `"name" <address>, name <address>, address`
     */
    public static function line(string $header, string $value, string $charset): string
    {
        if (self::isAscii($value)) {
            return $header . ': ' . $value;
        }
        if (!\in_array(\preg_replace('/^resent-/', '', \strtolower($header)), self::ADDRESSES, true)) {
            return $header . ': ' . self::encodedWords($value, $charset);
        }
        // The parts of a name, in quotes or without them. What stands in front of a comma or at the end is an address
        $value = \preg_replace_callback(
            '/(?:"((?:[^"\\\]++|\\\.)*+)"(?:[ \t]++(?=<))?|[^ \t",<>][^",<>]*+(*SKIP)(?=["<]))(?=([^ \t,])?)/s',
            static function (array $name) use ($charset): string {
                if (self::isAscii($name[0])) {
                    return $name[0];
                }

                // What follows gets a line of its own, as a space has to stand behind an encoded word
                $quoted = $name[0][0] === '"';

                return self::encodedWords($quoted ? \stripslashes($name[1]) : \rtrim($name[0], " \t"), $charset) . ($quoted && !isset($name[2]) ? '' : "\r\n ");
            },
            $value,
        ) ?? $value;

        // Each address starts a line: one of more than 998 characters is not allowed. A comma in quotes is part of a name
        return $header . ': ' . (\preg_replace('/"(?:[^"\\\]++|\\\.)*+"(*SKIP)(*FAIL)|, /s', ",\r\n ", $value) ?? $value);
    }

    /**
     * One parameter of a header, such as `filename="report.pdf"`. A long one goes in numbered parts, each on a line of its
     * own (RFC 2231), because a line may have 998 characters. A shorter one stays whole: not every mail program joins parts.
     */
    public static function parameter(string $name, string $value, string $charset): string
    {
        if (self::isAscii($value)) {
            return $name . '="' . $value . '"';
        }
        $text = $charset . "''" . \rawurlencode($value);
        if (\strlen($text) <= 800) {
            return $name . '*=' . $text;
        }
        \preg_match_all('/(?:%..|[^%]){1,250}/', $text, $parts);

        return \implode(";\r\n ", \array_map(static fn (int $part, string $piece): string => "{$name}*{$part}*={$piece}", \array_keys($parts[0]), $parts[0]));
    }

    /**
     * Nine characters in each word: at most 60 bytes, so that the first line keeps to 76 with a header name of up to 14.
     */
    private static function encodedWords(string $text, string $charset): string
    {
        if (\strcasecmp($charset, 'utf-8') === 0) {
            // Half a character, as at the end of a text that a program has cut, becomes the sign for that (U+FFFD)
            $text = (string) \json_decode((string) \json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
            \preg_match_all('/.{1,9}/us', $text, $found);
        }

        // No character may be cut in two, so text in another charset goes in one piece
        return \implode("\r\n ", \array_map(static fn (string $part): string => '=?' . $charset . '?B?' . \base64_encode($part) . '?=', $found[0] ?? [$text]));
    }

    private static function isAscii(string $text): bool
    {
        return !\preg_match('/[\x80-\xff]/', $text);
    }
}
