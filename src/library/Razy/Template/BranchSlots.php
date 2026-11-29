<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Blocks written inside an {@if} branch (1148): each one is a marker in the
 * block's text, filled with the block's output after the branch is chosen.
 *
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Template;

use Closure;

/**
 * Maps branch markers to the logical block name and its concrete definition.
 *
 * A block outside any function tag stays its own structure entry, as before. One
 * inside `{@if}` cannot: the condition is only known at render time and decides
 * whether the block prints at all. Its place in the enclosed text is a marker
 * that no template character can spell (ESC + a random per-block token); `{@if}`
 * keeps or drops it with its branch, and the entity fills the markers that are
 * left. Values are substituted after the fill, so a value cannot become a marker.
 *
 * @class BranchSlots
 */
final class BranchSlots
{
    /** @var array<string, array{string, Block}> marker => [logical name, definition] */
    private array $markers = [];

    /** @var array<string, array{int, bool}> The first START location for each logical name */
    private array $startBranches = [];

    private string $prefix;

    public function __construct()
    {
        $this->prefix = "\x1Brz-block:" . \bin2hex(\random_bytes(8)) . ':';
    }

    /** @param array{int, bool} $branch */
    public function rememberStart(string $name, array $branch): void
    {
        $this->startBranches[$name] = $branch;
    }

    /** @param array{int, bool}|null $branch */
    public function isOppositeStart(string $name, ?array $branch): bool
    {
        $first = $this->startBranches[$name] ?? null;

        return null !== $first && $branch === [$first[0], !$first[1]] && !isset($this->markers[$this->marker($name, true)]);
    }

    public function mark(string $name, Block $block, bool $alternate = false): string
    {
        $marker = $this->marker($name, $alternate);
        $this->markers[$marker] = [$name, $block];

        return $marker;
    }

    public function has(string $name): bool
    {
        return isset($this->markers[$this->marker($name, false)]);
    }

    /** @param Closure(string, Block): string $render */
    public function fill(string $content, Closure $render): string
    {
        if ([] === $this->markers || !\str_contains($content, $this->prefix)) {
            return $content;
        }
        $output = [];
        foreach ($this->markers as $marker => [$name, $block]) {
            if (\str_contains($content, $marker)) {
                $output[$marker] = $render($name, $block);
            }
        }

        return \strtr($content, $output);
    }

    private function marker(string $name, bool $alternate): string
    {
        return $this->prefix . $name . ($alternate ? ':alternate' : '') . "\x1B";
    }
}
