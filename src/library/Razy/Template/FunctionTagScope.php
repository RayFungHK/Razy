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
    /**
     * One tag in a line, as Entity::FUNCTION_TAG_PATTERN reads it: a quoted argument is part of its tag,
     * so a `{/name}` inside quotes closes nothing. An opening tag may continue on the next line.
     */
    private const TAG_PATTERN = '/\.(*SKIP)(*FAIL)|{(?:@(?<open>\w+)(?:(?<q>[\'"])(?:\\\\.|(?!\k<q>).)*\k<q>|[^{}])*}?|\/(?<close>\w+)}|#[^}]*(?:}|$))/';

    /** Function tags that print at most one branch of their body, unchanged: a block may sit inside them */
    private const BRANCH_TAGS = ['if'];

    /** @var list<array{0: string, 1: string, 2: string|null}> [tag, opened at, first structural tag it holds] */
    private array $open = [];

    /** True while a {#comment} tag continues onto the next line */
    private bool $inTagComment = false;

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
        return [] !== $this->open;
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
     * At the end of the block: a function tag that wraps an include or a block must be closed.
     *
     * @throws TemplateException
     */
    public function assertClosed(): void
    {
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
     * @throws TemplateException When the line closes or splits a tag opened outside this block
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
        if (!\str_contains($line, '{@') && !\str_contains($line, '{/') && !\str_contains($line, '{#')) {
            return;
        }
        if (!\preg_match_all(self::TAG_PATTERN, $line, $tags, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            return;
        }
        foreach ($tags as $tag) {
            if (\str_starts_with($tag[0], '{#')) {
                $this->inTagComment = !\str_ends_with($tag[0], '}');
                continue;
            }
            if (null !== $tag['close']) {
                $this->close($tag['close'], $where);
                continue;
            }
            if ('else' === $tag['open'] && !$this->has('if')) {
                $this->assertNotOuter('if', '{@else}', 'belongs to', $where);
            }
            $plugin = $this->source->loadPlugin('function', $tag['open']);
            if ($plugin && $plugin->isEncloseContent()) {
                $this->open[] = [$tag['open'], $where, null];
            }
        }
    }

    /**
     * A closing tag closes the innermost open tag when the names match. As at render time
     * (Entity::parseFunctionTag()), one that crosses a still-open inner tag closes nothing;
     * when the tags it crosses wrap an include or a block, that is a parse error. One that
     * matches only a tag opened outside this block would cut the block in two.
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
        for ($i = $top - 1; $i >= 0; --$i) {
            if ($this->open[$i][0] === $name) {
                $this->assertNotCrossing($i, $where);

                return;
            }
        }
        $this->assertNotOuter($name, '{/' . $name . '}', 'closes', $where);
    }

    /**
     * @throws TemplateException When the frames from $i up wrap an include or a block
     */
    private function assertNotCrossing(int $i, string $where): void
    {
        foreach (\array_slice($this->open, $i) as [, , $held]) {
            if (null !== $held) {
                [$fn, $at] = $this->open[$i];
                [$inner, $innerAt] = \end($this->open);

                throw new TemplateException(\sprintf('{/%s} at %s closes {@%s} opened at %s while {@%s} opened at %s is still open, and they wrap %s. Close {/%s} first.', $fn, $where, $fn, $at, $inner, $innerAt, $held, $inner));
            }
        }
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
