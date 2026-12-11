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
use Razy\Contract\MiddlewareInterface;

/**
 * Global middleware enforcing route-declared abilities (AUTHZ-RAIL).
 *
 * Reads the ability NAME the dispatcher copied into routed context
 * (`$context['authz']`, same travel shape as csrf_exempt) and asks the
 * dist's Gate. Routes without a declaration pass through untouched —
 * mounting this middleware is inert on every site that never calls
 * `Route::can()`, which keeps it permanently mounted (zero-BC doors,
 * the CSRF rail's posture).
 *
 * Unlike CSRF this guards EVERY verb — authorization is about who may
 * access, not about replay: a GET page view is exactly what view-
 * permissions protect. Fail-closed: an undefined ability denies (the
 * Denial names that misconfiguration honestly rather than waving the
 * request past a guard that was never installed).
 *
 * RZ-06: with an identity resolver registered, a signed-out request on an
 * ability route is refused as 401 and a resolver failure as 503 before any
 * ability runs. Ability predicates receive `$context['principal']`.
 */
class Middleware implements MiddlewareInterface
{
    /**
     * @param Closure $denial fn(array $context, string $ability, bool $undefined): mixed;
     *                        `$context['unauthenticated']` marks sign-out and `$context['unavailable']` marks a resolver failure
     * @param Identity|null $identity RZ-06: the dist's request-scoped principal (null = none)
     */
    public function __construct(
        private readonly Gate $gate,
        private readonly Closure $denial,
        private readonly ?Identity $identity = null,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function handle(array $context, Closure $next): mixed
    {
        $this->identity?->enterScope();

        try {
            // RZ-06: refresh cached identity before every route (ability or not)
            // so a cold-boot null or pre-logout hook read never leaks into the
            // handler, while preserving a latched resolver outage without calling
            // the resolver.
            if ($this->identity !== null && !$this->identity->isUnavailable()) {
                $this->identity->reset();
            }

            $ability = $context['authz'] ?? null;

            if ($ability === null || !\is_string($ability) || $ability === '') {
                return $next($context);
            }

            if ($this->identity?->hasResolver()) {
                $principal = $this->identity->principal($context);
                if ($this->identity->isUnavailable()) {
                    return ($this->denial)(['unavailable' => true, 'unauthenticated' => false] + $context, $ability, false);
                }
                if ($principal === null) {
                    // Signed out: 401 (sign in), not 403. The ability is never asked.
                    return ($this->denial)(['unavailable' => false, 'unauthenticated' => true] + $context, $ability, false);
                }
                $context['principal'] = $principal;
            }

            $verdict = $this->gate->check($ability, $context);

            if ($verdict === true) {
                return $next($context);
            }

            return ($this->denial)(['unavailable' => false, 'unauthenticated' => false] + $context, $ability, $verdict === null);
        } finally {
            // RZ-06: clear request-scoped identity only when leaving the outermost
            // standalone invocation; an enclosing Distributor/middleware owns cleanup.
            $this->identity?->leaveScope();
        }
    }
}
