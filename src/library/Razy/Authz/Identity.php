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

namespace Razy\Authz;

use Closure;
use LogicException;
use Throwable;

/**
 * RZ-06: the request-scoped principal of one dist.
 *
 * One module registers the resolver (`$agent->identity(fn (array $context): ?Principal => …)`);
 * it runs at most once per request. On a fresh distributor the first request
 * keeps any lookup made during cold-boot `__onLoad`/`__onRequire`, `Domain::dispose()`
 * clears it after `__onDispose()`, and `Distributor::beginResponse()` calls `reset()`
 * at the start of every subsequent request (worker mode keeps this object alive).
 * A throwing resolver marks identity as unavailable and yields no principal.
 */
final class Identity
{
    private ?Closure $resolver = null;

    private ?string $owner = null;

    private bool $resolved = false;

    private bool $unavailable = false;

    /** Request marker the cached principal belongs to. */
    private mixed $resolvedIn = null;

    private ?Principal $principal = null;

    /** Active request/middleware scope depth; reset-on-exit fires only at depth 0. */
    private int $scopeDepth = 0;

    private static function requestMarker(): mixed
    {
        return $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
    }

    /**
     * @param Closure(array<string, mixed>): ?Principal $resolver
     *
     * @throws LogicException If another module already owns the resolver.
     */
    public function setResolver(Closure $resolver, string $owner): void
    {
        if ($this->owner !== null && $this->owner !== $owner) {
            throw new LogicException("The dist identity resolver is owned by '{$this->owner}'; '{$owner}' cannot replace it.");
        }
        $this->resolver = $resolver;
        $this->owner = $owner;
        $this->reset();
    }

    public function hasResolver(): bool
    {
        return $this->resolver !== null;
    }

    /**
     * The principal for this request (resolved on first call, then cached).
     * Returns null if the resolver throws or finds no principal.
     *
     * @param array<string, mixed> $context routed context, when available
     */
    public function principal(array $context = []): ?Principal
    {
        $this->resetIfRequestChanged();
        if ($this->resolved || $this->resolver === null) {
            return $this->principal;
        }
        $this->resolved = true;
        $this->resolvedIn = self::requestMarker();

        try {
            $principal = ($this->resolver)($context);
            $this->principal = $principal instanceof Principal ? $principal : null;
            $this->unavailable = false;
        } catch (Throwable $e) {
            $this->principal = null;
            $this->unavailable = true;
            // PHP appends the source path of anonymous classes after a NUL byte.
            $exceptionClass = \explode("\0", $e::class, 2)[0];
            \error_log('[Razy] identity resolver failed (' . $this->owner . '): ' . $exceptionClass . ' at ' . \basename($e->getFile()) . ':' . $e->getLine());
        }

        return $this->principal;
    }

    /**
     * Whether the resolver failed during this request. Does not run the resolver.
     */
    public function isUnavailable(): bool
    {
        $this->resetIfRequestChanged();

        return $this->unavailable;
    }

    /**
     * Forget the cached resolution (start of a request; after sign-in/out).
     */
    public function reset(): void
    {
        $this->resolved = false;
        $this->unavailable = false;
        $this->resolvedIn = null;
        $this->principal = null;
    }

    /**
     * @internal Enter a request or middleware scope.
     */
    public function enterScope(): void
    {
        ++$this->scopeDepth;
    }

    /**
     * @internal Leave a request or middleware scope, resetting when the outermost
     *           scope exits and requests cleanup.
     */
    public function leaveScope(bool $reset = true): void
    {
        if ($this->scopeDepth > 0) {
            --$this->scopeDepth;
        }
        if ($reset && $this->scopeDepth === 0) {
            $this->reset();
        }
    }

    private function resetIfRequestChanged(): void
    {
        // FrankenPHP refreshes $_SERVER per request. Callers before or outside
        // Distributor::beginResponse() also need a fresh resolution when the
        // request timestamp changes (compared without string truncation).
        if ($this->resolved && $this->resolvedIn !== self::requestMarker()) {
            $this->reset();
        }
    }
}
