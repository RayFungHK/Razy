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

use Razy\Exception\TemplateException;

/**
 * Shares child lookup and block defaults among matching definitions.
 *
 * @internal
 */
trait PairedBlockDefinitions
{
    /** @var list<self>|null Definitions for this logical block, including this one */
    private ?array $definitions = null;

    /** @var array<string, self> Active recursion targets by logical child name */
    private array $recursionTargets = [];

    /** The logical START used for lookup when this wrapper is paired with a direct child. */
    private ?self $pairedStart = null;

    private function findChild(string $name): ?self
    {
        if (isset($this->blocks[$name])) {
            return $this->blocks[$name]->pairedStart ?? $this->blocks[$name];
        }
        foreach ($this->definitions ?? [] as $definition) {
            if (isset($definition->blocks[$name])) {
                return $definition->blocks[$name]->pairedStart ?? $definition->blocks[$name];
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
        $childKinds = [];
        foreach ($members as $member) {
            foreach ($member->blocks as $name => $child) {
                if (($member->recursionTargets[$name] ?? null) === $child) {
                    $childKinds[$name]['RECURSION'] = true;
                } elseif ($child->parent === $member && $child->getName() === $name) {
                    $childKinds[$name][$child->type] = true;
                    $first = $children[$child->type][$name] ??= $child;
                    $first->pairWith($child);
                }
            }
        }
        foreach ($childKinds as $name => $kinds) {
            if (isset($kinds['RECURSION']) && \count($kinds) > 1) {
                throw new TemplateException(\sprintf('Paired block "%s" has incompatible child "%s" (%s). Use distinct names in the two branches.', $this->path, $name, \implode(' and ', \array_keys($kinds))));
            }
            if (isset($children['START'][$name], $children['WRAPPER'][$name])) {
                $this->pairWrappedStart($children['START'][$name], $children['WRAPPER'][$name], $name);
            }
        }
    }

    private function pairWrappedStart(self $start, self $wrapper, string $name): void
    {
        foreach ($wrapper->definitions ?? [$wrapper] as $definition) {
            $inner = $definition->blocks[$name] ?? null;
            if (!$inner || 'START' !== $inner->type || $inner->parent !== $definition) {
                throw new TemplateException(\sprintf('Paired block "%s" has a wrapper child "%s" without a matching inner START.', $this->path, $name));
            }
            $start->pairWith($inner);
            // Wrapper markup reads the shared defaults without joining the child lookup group.
            $definition->parameters = &$start->parameters;
            $definition->pairedStart = $start;
        }
    }
}
