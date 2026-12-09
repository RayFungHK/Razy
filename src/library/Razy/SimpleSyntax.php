<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Parser for the Razy Simple Syntax, a lightweight expression language
 * supporting delimiter-based splitting and nested parenthetical grouping.
 *
 *
 * @license MIT
 */

namespace Razy;

use Closure;
use InvalidArgumentException;
use Razy\Exception\SyntaxException;

/**
 * Simple Syntax parser for expression tokenization.
 *
 * Provides static methods to split expressions by configurable delimiters while
 * respecting quoted strings, bracketed expressions, and nested parentheses.
 * The parser first groups parenthetical sub-expressions into nested arrays,
 * then splits each group by the specified delimiter characters.
 *
 * @class SimpleSyntax
 */
class SimpleSyntax
{
    /**
     * Hard input-length ceiling for the tokenizer.
     *
     * The split regex uses recursion and (*SKIP) constructs tuned for the
     * developer-authored fragments it normally sees (WHERE clauses, join
     * syntax, version constraints — bytes to low hundreds). One consumer can
     * see REMOTE bytes: VersionUtil parses requirement strings from package
     * metadata. The PCRE backtrack limit already forces preg_split() to return
     * false on pathological input (handled), but rejecting oversized input
     * upfront keeps that failure cheap instead of paying backtracking cost
     * first. 16 KiB is orders of magnitude above any legitimate expression.
     */
    private const MAX_SYNTAX_LENGTH = 16384;

    /**
     * Parse the Simple Syntax by given delimiter.
     *
     * @param string $syntax
     * @param string $delimiter
     * @param string $negativeLookahead
     * @param callable|null $parser
     * @param bool $notCaptureDelimiter
     *
     * @return array
     */
    public static function parseSyntax(string $syntax, string $delimiter = ',|', string $negativeLookahead = '', ?callable $parser = null, bool $notCaptureDelimiter = false): array
    {
        self::assertSize($syntax);

        $clips = self::parseParens($syntax);

        if (\is_callable($parser)) {
            $parser = $parser(...);
        }

        return self::splitClips($clips, $delimiter, $negativeLookahead, $parser, $notCaptureDelimiter);
    }

    /**
     * Extract the string that containing `(` and `)` into a nested array.
     *
     * @param string $text
     *
     * @return array
     *
     * @throws SyntaxException on a stray ')' or an unclosed '('
     */
    public static function parseParens(string $text): array
    {
        self::assertSize($text);

        // Recursive closure that consumes the input string, grouping content between '(' and ')'
        $closure = function (string &$clip, bool $opening = false) use (&$closure) {
            $extracted = [];
            // '' only: a falsy check also ended the input at "0" and dropped it (`where('0')` lost its clause)
            if ('' === $clip) {
                if ($opening) {
                    // A '(' as the very last character: nothing left to close it
                    throw new SyntaxException('Unbalanced parenthesis: a "(" is never closed.');
                }

                return $extracted;
            }

            // Match the next unescaped '(' or ')' while skipping quoted strings,
            // bracketed expressions and nested function calls
            while (\preg_match('/(?:\\\.|(?<w>\[)(?:\\\.(*SKIP)|[^\[\]])*]|(?<q>[\'"`])(?:\\\.(*SKIP)|(?!\k<q>).)*\k<q>|(\w+\((?:[^()]|(?-1))*\)))(*SKIP)(*FAIL)|[()]/', $clip, $matches, PREG_OFFSET_CAPTURE)) {
                // Capture any text preceding the matched parenthesis
                if ($matches[0][1] > 0) {
                    $extracted[] = \substr($clip, 0, $matches[0][1]);
                }

                // Advance past the matched character
                $clip = \substr($clip, (int) $matches[0][1] + 1);
                if (')' == $matches[0][0]) {
                    // Closing paren: closes the group we are in. At the top level it is a stray
                    // ')', which used to discard everything parsed so far (RZ-47)
                    if (!$opening) {
                        throw new SyntaxException('Unbalanced parenthesis: a ")" with no matching "(".');
                    }

                    return $extracted;
                }
                // Opening paren: recurse to capture the nested group
                $extracted[] = $closure($clip, true);
            }

            // Append any remaining text after the last parenthesis match
            if ('' !== $clip) {
                $extracted[] = $clip;
            }
            if ($opening) {
                // The text ended inside a group: an unclosed '(' (was read as if closed)
                throw new SyntaxException('Unbalanced parenthesis: a "(" is never closed.');
            }

            return $extracted;
        };

        return $closure($text);
    }

    /**
     * Split every clip by the delimiter, group by group. A method, not a closure that
     * refers to itself: that cycle would keep whatever $parser captured (RZ-DB-SESSION).
     */
    private static function splitClips(array $clips, string $delimiter, string $negativeLookahead, ?Closure $parser, bool $notCaptureDelimiter): array
    {
        $extracted = [];
        foreach ($clips as $clip) {
            if (\is_array($clip)) {
                $extracted[] = self::splitClips($clip, $delimiter, $negativeLookahead, $parser, $notCaptureDelimiter);
            } else {
                $splits = \preg_split('/(?:(?<q>[\'"`])(?:\\\.(*SKIP)|(?!\k<q>).)*\k<q>|\[(?:\\\.(*SKIP)|[^\[\]])*]|\((?:\\\.(*SKIP)|[^()])*\)|\\\.|(\w+\((?:[^()]|(?-1))*\)))(*SKIP)(*FAIL)|\s*([' . \preg_quote($delimiter, '/') . ']' . (($negativeLookahead) ? '(?![' . \preg_quote($negativeLookahead, '/') . '])' : '') . ')\s*/', $clip, -1, ($notCaptureDelimiter) ? PREG_SPLIT_NO_EMPTY : PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
                if (false === $splits) {
                    throw new InvalidArgumentException('The delimiter or the ignored lookahead characters is invalid.');
                }

                // Apply the optional user-defined parser to each split token
                if ($parser) {
                    foreach ($splits as &$split) {
                        $split = $parser($split);
                    }
                }

                $extracted = \array_merge($extracted, $splits);
            }
        }

        return $extracted;
    }

    /**
     * Reject pathological inputs before the regex engine pays for them.
     *
     * @throws InvalidArgumentException
     */
    private static function assertSize(string $input): void
    {
        if (\strlen($input) > self::MAX_SYNTAX_LENGTH) {
            throw new InvalidArgumentException('Simple syntax expression exceeds the ' . self::MAX_SYNTAX_LENGTH . '-byte limit.');
        }
    }
}
