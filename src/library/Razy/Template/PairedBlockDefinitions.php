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
 * Shares child lookup and block defaults among matching definitions.
 *
 * @internal
 */
trait PairedBlockDefinitions
{
    /** @var list<self>|null Definitions for this logical block, including this one */
    private ?array $definitions = null;

    private function findChild(string $name): ?self
    {
        if (isset($this->blocks[$name])) {
            return $this->blocks[$name];
        }
        foreach ($this->definitions ?? [] as $definition) {
            if (isset($definition->blocks[$name])) {
                return $definition->blocks[$name];
            }
        }

        return null;
    }

    private function pairWith(self $other): void
    {
        $members = $this->definitions ?? [$this];
        if (\in_array($other, $members, true)) {
            return;
        }
        $members = [...$members, ...($other->definitions ?? [$other])];
        foreach ($members as $member) {
            $member->definitions = $members;
            if ($member !== $this) {
                $member->parameters = &$this->parameters;
            }
        }

        $children = [];
        foreach ($members as $member) {
            foreach ($member->blocks as $name => $child) {
                // USE and RECURSION are references, not declarations of descendants.
                if ($child->parent !== $member || $child->getName() !== $name) {
                    continue;
                }
                $first = $children[$child->type][$name] ??= $child;
                $first->pairWith($child);
            }
        }
    }
}
