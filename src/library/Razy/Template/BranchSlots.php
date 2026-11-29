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
 * Maps block names to the text markers that stand for them inside a branch.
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
    /** @var array<string, string> marker => block name */
    private array $markers = [];

    private string $prefix;

    public function __construct()
    {
        $this->prefix = "\x1Brz-block:" . \bin2hex(\random_bytes(8)) . ':';
    }

    /**
     * The marker that stands for block $name in the text.
     */
    public function mark(string $name): string
    {
        $marker = $this->prefix . $name . "\x1B";
        $this->markers[$marker] = $name;

        return $marker;
    }

    /**
     * Whether block $name already has a marker.
     */
    public function has(string $name): bool
    {
        return \in_array($name, $this->markers, true);
    }

    /**
     * Replace the markers left in $content with $render(block name).
     *
     * @param Closure(string): string $render
     */
    public function fill(string $content, Closure $render): string
    {
        if ([] === $this->markers || !\str_contains($content, $this->prefix)) {
            return $content;
        }
        $output = [];
        foreach ($this->markers as $marker => $name) {
            if (\str_contains($content, $marker)) {
                $output[$marker] = $render($name);
            }
        }

        return \strtr($content, $output);
    }
}
