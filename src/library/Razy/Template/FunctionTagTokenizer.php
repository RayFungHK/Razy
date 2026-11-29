<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Template;

/**
 * Reads the same function tokens from a line at load time or a segment at render time.
 *
 * @internal
 */
final class FunctionTagTokenizer
{
    /**
     * Quoted argument content, with its delimiter captured as q.
     * A backslash before a closing delimiter stays in the value.
     */
    public const QUOTED_BODY = <<<'REGEX'
        (?:\\(?!\k<q>(?=[},|)\r\n]|\z|\h+(?:[}"'$\r\n]|\w+=|(?:-?\d+(?:\.\d+)?|true|false)(?=[\s}]|\z)|\z)))[\s\S]|\\(?=\k<q>|\z)|(?!\k<q>)[^\\])*+
        REGEX;

    private const START_PATTERN = '~{@(?<name>\w+)|{[/#]~';

    private const TOKEN_PATTERN = <<<'REGEX'
        ~\G(?:{@(?<open>\w+)(?<args>(?:(?<q>["'])
        REGEX
        . self::QUOTED_BODY . <<<'REGEX'
        \k<q>|[^{}"'])*+)(?:}|(?<unquotedBrace>(?=\{))|(?<pending>["'].*|)\z)|{/(?<close>\w+)}|{#(?<comment>[^}]*)(?:}|\z))~s
        REGEX;

    // A bare divider may contain whitespace and template comments before its closing brace.
    private const DIVIDER_PATTERN = '~\G{@(?<open>else)(?<dividerBody>(?:\s++|\{#[^}]*})*+)(?:}|(?<pending>(?<dividerComment>\{#[^}]*)?)\z)~';

    /**
     * @return array<int|string, array{0: string|null, 1: int}>|null Matches and byte offsets
     */
    public static function next(Source|Block $context, string $text, int $offset = 0, bool $inIf = false): ?array
    {
        $flags = PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL;
        while (\preg_match(self::START_PATTERN, $text, $start, $flags, $offset)) {
            [$prefix, $at] = $start[0];
            $name = $start['name'][0];
            if (null !== $name && ('else' === $name ? !$inIf : !$context->loadPlugin('function', $name))) {
                // Unknown openers and out-of-context else are literal text without arguments.
                return [0 => [$prefix, $at]] + \array_fill_keys(['open', 'args', 'close', 'comment', 'unquotedBrace', 'pending'], [null, -1]);
            }
            if ('else' === $name && \preg_match(self::DIVIDER_PATTERN, $text, $token, $flags, $at)) {
                return $token + \array_fill_keys(['args', 'close', 'comment', 'unquotedBrace'], [null, -1]);
            }
            if (\preg_match(self::TOKEN_PATTERN, $text, $token, $flags, $at)) {
                return $token;
            }
            $offset = $at + \strlen($prefix);
        }

        return null;
    }
}
