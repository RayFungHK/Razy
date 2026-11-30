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
    /** Function tags that print at most one branch of their body, unchanged: a block may sit inside them */
    private const BRANCH_TAGS = ['if'];

    /** @var list<array{0: string, 1: string, 2: string|null, 3: string|null, 4: int, 5: bool, 6: array{string, string}|null}> [tag, opened at, first structural tag, first quoted closer, frame ID, else branch, possible swallowed closer (divider location, comment location)] */
    private array $open = [];

    private int $frameId = 0;

    /** True while a {#comment} tag continues onto the next line */
    private bool $inTagComment = false;

    private ?string $outerDividerAt = null;

    /** @var array{tag: string, text: string, where: string, quoted: bool, commentAt: string|null}|null */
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
     * @return array{int, bool}|null The current local if and whether its else was reached
     */
    public function branch(): ?array
    {
        $frame = \end($this->open);

        return $frame && 'if' === $frame[0] ? [$frame[4], $frame[5]] : null;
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
        if ('END' === $kind) {
            $this->assertNoSwallowedCloser();
        }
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
        if (null !== ($this->pending['commentAt'] ?? null)) {
            $this->unexpectedBrace('else', $this->pending['where'], $this->pending['commentAt']);
        }
        if ($this->pending['quoted'] ?? false) {
            throw new TemplateException(\sprintf('Unterminated quoted argument in {@%s} started at %s.', $this->pending['tag'], $this->pending['where']));
        }
        $this->assertNoSwallowedCloser();
        foreach ($this->open as [$fn, $at, $held, $quotedAt]) {
            if (null !== $held) {
                throw new TemplateException(\sprintf('{@%s} opened at %s is never closed, and it wraps %s. Close it with {/%s}.', $fn, $at, $held, $fn));
            }
            if (null !== $quotedAt) {
                throw new TemplateException(\sprintf('{@%s} opened at %s is never closed. The quoted {/%s} at %s is argument text.', $fn, $at, $fn, $quotedAt));
            }
        }
    }

    /** A structural directive can end the current text segment. */
    public function finishText(string $kind, string $name, string $where): void
    {
        if (null !== $this->outerDividerAt && 'END' !== $kind) {
            throw new TemplateException(\sprintf("'%s BLOCK: %s' at %s interrupts a possible {@else} begun at %s. Complete the tag before the directive.", $kind, $name, $where, $this->outerDividerAt));
        }
        $this->outerDividerAt = null;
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
            $commentAt = $this->pending['commentAt'] ?? null;
            if (null !== $commentAt && \substr($line, \max(0, $end - 4), 5) === '{/if}') {
                // The comment may quote an if closer. Require the enclosing frame to close on its own.
                $this->open[\count($this->open) - 1][6] ??= [$this->pending['where'], $commentAt];
            }
            $this->inTagComment = false;
            $line = \substr($line, $end + 1);
        }
        if (null !== $this->outerDividerAt) {
            $this->trackOuterDivider($this->outerDividerAt, $line);
        }
        $pending = $this->pending;
        $this->pending = null;
        $line = ($pending['text'] ?? '') . $line;
        $offset = 0;
        while (null !== ($match = FunctionTagTokenizer::next($this->source, $line, $offset, null !== $this->branch()))) {
            [$tag, $at] = $match[0];
            $offset = $at + \strlen($tag);
            if (null !== $match['comment'][0]) {
                $this->inTagComment = !\str_ends_with($tag, '}');
                if (!$this->inTagComment && null !== $this->outerDividerAt) {
                    $this->trackOuterDivider($this->outerDividerAt, $line, $offset);
                }
                continue;
            }
            $tagWhere = 0 === $at ? ($pending['where'] ?? $where) : $where;
            $open = $match['open'][0];
            if (null !== $match['pending'][0]) {
                $this->noteQuotedClosers($tag, $tagWhere);
                $this->rememberPending($match, $tag, $tagWhere, $where, 0 === $at ? ($pending['commentAt'] ?? null) : null);
                continue;
            }
            if (null !== $match['close'][0]) {
                $this->close($match['close'][0], $tagWhere);
                continue;
            }
            $this->trackOpener($open, $match['unquotedBrace'][0], $tag, $tagWhere, 0 === $at ? ($pending['commentAt'] ?? $where) : $where, $line, $offset);
            $this->noteQuotedClosers($match['args'][0] ?? '', $tagWhere);
        }
    }

    private function assertNoSwallowedCloser(): void
    {
        foreach ($this->open as $frame) {
            if (null !== $frame[6]) {
                $this->unexpectedBrace('else', ...$frame[6]);
            }
        }
    }

    /** @param array<int|string, array{0: string|null, 1: int}> $match */
    private function rememberPending(array $match, string $tag, string $tagWhere, string $where, ?string $commentAt): void
    {
        $open = $match['open'][0] ?? '';
        $this->inTagComment = isset($match['dividerComment'][0]);
        $quote = $this->inTagComment ? '' : ($match['pending'][0][0] ?? '');
        if ($this->inTagComment) {
            $commentAt = $where;
        } elseif (\str_contains($match['dividerBody'][0] ?? '', '{#')) {
            $commentAt ??= $where;
        }
        // Retain a closed comment marker so a continued divider still requires a bare close.
        // Keep only the opener and quote after LF, which already consumed any preceding escape.
        $prefix = null !== $commentAt
            ? '{@else {#}'
            : (\str_ends_with($tag, "\n") ? '{@' . $open . ' ' . $quote : $tag);
        $this->pending = ['tag' => $open, 'text' => $prefix, 'where' => $tagWhere, 'quoted' => '' !== $quote, 'commentAt' => $commentAt];
    }

    private function trackOuterDivider(string $at, string $line, int $offset = 0): void
    {
        \preg_match('/\G\s*(}|\{#|\z)/', $line, $match, 0, $offset);
        $end = $match[1] ?? null;
        if ('}' === $end) {
            $this->assertNotOuter('if', '{@else}', 'belongs to', $at);
        }
        $this->outerDividerAt = ('' === $end || '{#' === $end) ? $at : null;
    }

    private function noteQuotedClosers(string $args, string $where): void
    {
        if (!\str_contains($args, '{/')) {
            return;
        }
        foreach ($this->open as $i => [$name]) {
            if (\str_contains($args, '{/' . $name . '}')) {
                $this->open[$i][3] ??= $where;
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
        if ($top >= 0) {
            if ($this->open[$top][0] === $name) {
                $swallowed = $this->open[$top][6];
                \array_pop($this->open);
                if (null !== $swallowed && $top > 0) {
                    $this->open[$top - 1][6] ??= $swallowed;
                }

                return;
            }
            $frames = $this->frames();
            $inner = \array_pop($frames);
            foreach (\array_reverse($frames) as [$fn, $at]) {
                if ($fn === $name) {
                    throw new TemplateException(\sprintf('{/%s} at %s closes {@%s} opened at %s while {@%s} opened at %s is still open. Close the inner {/%s} from %s first.', $name, $where, $name, $at, $inner[0], $inner[1], $inner[0], $inner[1]));
                }
            }
        }
        $this->assertNotOuter($name, '{/' . $name . '}', 'closes', $where);
    }

    private function trackOpener(?string $open, ?string $unquotedBrace, string $tag, string $tagWhere, string $where, string $line, int $offset): void
    {
        if (null === $open) {
            // A bare divider in a child block still cannot split its parent's branch.
            if ('{@else' === $tag && [] === $this->open && [] !== $this->outer) {
                $this->trackOuterDivider($tagWhere, $line, $offset);
            }

            return;
        }
        if (null !== $unquotedBrace) {
            $this->unexpectedBrace($open, $tagWhere, $where);
        }
        if ('else' === $open) {
            $this->open[\count($this->open) - 1][5] = true;

            return;
        }
        $plugin = $this->source->loadPlugin('function', $open);
        if ($plugin && $plugin->isEncloseContent()) {
            $this->open[] = [$open, $tagWhere, null, null, ++$this->frameId, false, null];
        }
    }

    private function unexpectedBrace(string $name, string $openedAt, string $where): never
    {
        throw new TemplateException(\sprintf("Unexpected '{' in {@%s} opened at %s, at %s. Quote arguments that contain braces.", $name, $openedAt, $where));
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
