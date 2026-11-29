<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * The enclosing function tags open while one block's text is parsed, and which
 * structural tags may sit inside them (RZ-26, 1148).
 *
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Template;

use Razy\Exception\TemplateException;

/**
 * Tracks `{@if}`, `{@each}`, `{@push}`, … opened in a block's text and decides what
 * an INCLUDE or a block tag means inside them.
 *
 * - An INCLUDE inside any function tag is plain text inclusion: its lines join the
 *   enclosed text, so the tag treats them as if they were written in place.
 * - A block (START, WRAPPER, TEMPLATE, RECURSION, USE) may sit only inside `{@if}`:
 *   the chosen branch prints it once, the other branch drops it. `{@each}` and
 *   `{@repeat}` would print it once per pass and `{@push}` would move it.
 * - A block inside a branch must open and close in that branch.
 *
 * @class FunctionTagScope
 */
final class FunctionTagScope
{
    /** @internal Shared with the renderer so quoted arguments have the same boundaries. */
    public const TAG_PATTERN = '~' . self::OPEN_TAG . '}|' . self::CLOSE_TAG . '|' . self::COMMENT . '}~s';

    /** @internal Quoted argument content, with the delimiter captured as q. */
    public const QUOTED_BODY = <<<'REGEX'
        (?:(?s:\\.)|(?!\k<q>)[^\\])*+
        REGEX;

    // Consume the full quoted argument before looking for another tag.
    private const OPEN_TAG = '{@(?<open>\w+)(?<args>(?:(?<q>["\'])' . self::QUOTED_BODY . '\k<q>|[^{}"\'])*+)';

    private const CLOSE_TAG = '{/(?<close>\w+)}';

    private const COMMENT = '{#(?<comment>[^}]*)';

    // A line can end inside the argument list or a comment. Leave the incomplete token open.
    private const LINE_PATTERN = '~' . self::OPEN_TAG . '(?:}|(?<unquotedBrace>(?=\{))|(?<pending>["\'].*|)\z)|' . self::CLOSE_TAG . '|' . self::COMMENT . '(?:}|\z)~s';

    /** Function tags that print at most one branch of their body, unchanged: a block may sit inside them */
    private const BRANCH_TAGS = ['if'];

    /** @var list<array{0: string, 1: string, 2: string|null}> [tag, opened at, first structural tag it holds] */
    private array $open = [];

    /** True while a {#comment} tag continues onto the next line */
    private bool $inTagComment = false;

    /** @var array{tag: string, text: string, where: string, quoted: bool}|null */
    private ?array $pending = null;

    /**
     * @param Source $source Plugin lookup
     * @param string $blockName The block being parsed, for messages
     * @param list<array{0: string, 1: string}> $outer Tags open around this block in the blocks that hold it
     */
    public function __construct(private readonly Source $source, private readonly string $blockName = '', private readonly array $outer = [])
    {
    }

    /**
     * Whether a function tag is open at this point of the block's text.
     */
    public function isOpen(): bool
    {
        return [] !== $this->open || null !== $this->pending;
    }

    /**
     * The tags open around a child block opened here (outer ones first).
     *
     * @return list<array{0: string, 1: string}>
     */
    public function frames(): array
    {
        return [...$this->outer, ...\array_map(static fn (array $f): array => [$f[0], $f[1]], $this->open)];
    }

    /**
     * Accept a structural tag met while a function tag is open, or throw when it cannot work there.
     *
     * @param string $kind INCLUDE, START, END, WRAPPER, TEMPLATE, RECURSION or `USE x`
     * @param string $name The block name or include path
     * @param string $where path:line of the tag
     *
     * @throws TemplateException
     */
    public function admit(string $kind, string $name, string $where): void
    {
        $tag = \sprintf("'%s BLOCK: %s'", $kind, $name);
        if (null !== $this->pending) {
            throw new TemplateException(\sprintf('%s at %s interrupts {@%s} started at %s. Finish the function tag before the block directive.', $tag, $where, $this->pending['tag'], $this->pending['where']));
        }
        [$fn, $at] = \end($this->open);
        if ('END' === $kind) {
            throw new TemplateException(\sprintf('%s at %s is inside {@%s} opened at %s. Close {/%s} before the block ends.', $tag, $where, $fn, $at, $fn));
        }
        if ('INCLUDE' !== $kind) {
            foreach ($this->open as [$fn, $at]) {
                if (!\in_array($fn, self::BRANCH_TAGS, true)) {
                    throw new TemplateException(\sprintf(
                        '%s at %s is inside {@%s} opened at %s. Only {@if} can wrap a block: {@%s} repeats or moves its body, so the block would print more than once or somewhere else. Move the block outside {@%s}, or include a file that has no blocks.',
                        $tag,
                        $where,
                        $fn,
                        $at,
                        $fn,
                        $fn,
                    ));
                }
            }
        }
        foreach ($this->open as $i => $frame) {
            $this->open[$i][2] ??= $tag . ' at ' . $where;
        }
    }

    /**
     * At the end of the block, check unfinished quoted arguments and unclosed tags around structural directives.
     *
     * @throws TemplateException
     */
    public function assertClosed(): void
    {
        if ($this->pending['quoted'] ?? false) {
            throw new TemplateException(\sprintf('Unterminated quoted argument in {@%s} started at %s.', $this->pending['tag'], $this->pending['where']));
        }
        foreach ($this->open as [$fn, $at, $held]) {
            if (null !== $held) {
                throw new TemplateException(\sprintf('{@%s} opened at %s is never closed, and it wraps %s. Close it with {/%s}.', $fn, $at, $held, $fn));
            }
        }
    }

    /**
     * Update the open tags from one line of text.
     *
     * Only tags whose plugin encloses content count ({@if}, {@push}, {@repeat}, …).
     * Unknown tags print as text at render time, so they are ignored here too.
     *
     * @throws TemplateException For a crossing closer, malformed arguments, or a tag from outside this block
     */
    public function track(string $line, string $where): void
    {
        // A {#comment} runs to the first '}', across lines, as in Entity::parseFunctionTag()
        if ($this->inTagComment) {
            $end = \strpos($line, '}');
            if (false === $end) {
                return;
            }
            $this->inTagComment = false;
            $line = \substr($line, $end + 1);
        }
        $pending = $this->pending;
        $this->pending = null;
        $line = ($pending['text'] ?? '') . $line;
        if (!\str_contains($line, '{@') && !\str_contains($line, '{/') && !\str_contains($line, '{#')) {
            return;
        }
        if (!\preg_match_all(self::LINE_PATTERN, $line, $tags, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE)) {
            return;
        }
        foreach ($tags as $match) {
            [$tag, $offset] = $match[0];
            if (null !== $match['comment'][0]) {
                $this->inTagComment = !\str_ends_with($tag, '}');
                continue;
            }
            $tagWhere = 0 === $offset ? ($pending['where'] ?? $where) : $where;
            $open = $match['open'][0];
            if (null !== $match['pending'][0]) {
                $quote = $match['pending'][0][0] ?? '';
                // An LF already consumed any preceding escape. Keep only the opener and quote
                // to avoid rescanning earlier argument text on every continuation line.
                $prefix = \str_ends_with($tag, "\n") ? '{@' . $open . ' ' . $quote : $tag;
                $this->pending = ['tag' => $open, 'text' => $prefix, 'where' => $tagWhere, 'quoted' => '' !== $quote];
                continue;
            }
            if (null !== $match['close'][0]) {
                $this->close($match['close'][0], $tagWhere);
                continue;
            }
            $plugin = $this->source->loadPlugin('function', $open);
            if (null !== $match['unquotedBrace'][0]) {
                if ($plugin || 'else' === $open) {
                    throw new TemplateException(\sprintf("Unexpected '{' in {@%s} opened at %s, at %s. Quote arguments that contain braces.", $open, $tagWhere, $where));
                }

                continue;
            }
            if ('else' === $open && !$this->has('if')) {
                $this->assertNotOuter('if', '{@else}', 'belongs to', $tagWhere);
            }
            if ($plugin && $plugin->isEncloseContent()) {
                $this->open[] = [$open, $tagWhere, null];
            }
        }
    }

    /**
     * A closer must match the innermost open tag. A closer with no matching opener leaves the stack alone.
     *
     * @throws TemplateException
     */
    private function close(string $name, string $where): void
    {
        $top = \count($this->open) - 1;
        if ($top >= 0 && $this->open[$top][0] === $name) {
            \array_pop($this->open);

            return;
        }
        $frames = $this->frames();
        $inner = \array_pop($frames);
        foreach (\array_reverse($frames) as [$fn, $at]) {
            if ($fn === $name) {
                throw new TemplateException(\sprintf('{/%s} at %s closes {@%s} opened at %s while {@%s} opened at %s is still open. Close {/%s} first.', $name, $where, $name, $at, $inner[0], $inner[1], $inner[0]));
            }
        }
        $this->assertNotOuter($name, '{/' . $name . '}', 'closes', $where);
    }

    private function has(string $name): bool
    {
        foreach ($this->open as [$fn]) {
            if ($fn === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws TemplateException When $name is open outside this block
     */
    private function assertNotOuter(string $name, string $tag, string $verb, string $where): void
    {
        foreach (\array_reverse($this->outer) as [$fn, $at]) {
            if ($fn === $name) {
                throw new TemplateException(\sprintf(
                    "%s at %s %s {@%s} opened at %s, outside block '%s'. A block inside {@%s} must open and close in one branch.",
                    $tag,
                    $where,
                    $verb,
                    $fn,
                    $at,
                    $this->blockName,
                    $fn,
                ));
            }
        }
    }
}
