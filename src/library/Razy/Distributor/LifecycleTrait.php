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

declare(strict_types=1);

namespace Razy\Distributor;

use Razy\Exception\ConfigurationException;
use Razy\Module;

/**
 * The module lifecycle a Distributor and a Standalone app run the same way,
 * and the one flag that says it finished.
 *
 * @property ModuleRegistry $registry
 * @property RouteDispatcher $router
 * @property \Razy\Asset\Assets $assets
 * @property string $urlQuery
 *
 * @internal
 */
trait LifecycleTrait
{
    /** Whether the module lifecycle finished (awaits and __onReady ran), however the route then ended */
    private bool $coreInitialized = false;

    /** Whether the module lifecycle finished, so a worker may reuse this object through dispatch(). */
    public function isCoreInitialized(): bool
    {
        return $this->coreInitialized;
    }

    /**
     * The __onLoad stage, then the __onRequire stage. A module that fails one leaves the queue.
     */
    private function loadModules(): void
    {
        $this->router->closeInitStage();
        $this->registry->setQueue(\array_filter($this->registry->getQueue(), static fn (Module $module): bool => $module->prepare()));
        $this->registry->setQueue(\array_filter($this->registry->getQueue(), static fn (Module $module): bool => $module->validate()));
    }

    /**
     * Run the session and the lifecycle of a full boot; true when a web asset (RZ-09) or the
     * readiness probe (RZ-13) was the answer, so no route runs.
     *
     * Both are answered before the session and the route table (a probe must not open a session).
     * A worker's first request must finish the lifecycle (dispatch() needs it), so there they are
     * answered after it.
     */
    private function answeredAroundLifecycle(): bool
    {
        $worker = \defined('WORKER_MODE') && WORKER_MODE;
        $answered = fn (): bool => $this->assets->serve($this->urlQuery) || $this->answeredReadiness();
        if (!$worker && $answered()) {
            return true;
        }

        $this->setSession();
        $this->completeLifecycle();

        return $worker && $answered();
    }

    /**
     * Run the awaits and __onReady, then open the dispatch() fast path.
     *
     * The flag is set here, before any route runs: an XHR answer, a redirect and a 404 leave the
     * route by exception. An exception in this method leaves the flag down, so a failed boot is
     * never taken for a finished one.
     */
    private function completeLifecycle(): void
    {
        $this->registry->processAwaits();

        // Warn about unresolved await callbacks so developers know a dependency is missing
        foreach ($this->registry->getUnresolvedAwaits() as $entry) {
            \trigger_error(
                'Razy: Unresolved await — the following module(s) were never loaded: '
                . \implode(', ', $entry['missing']),
                E_USER_WARNING,
            );
        }

        $this->registry->notifyReady();
        $this->coreInitialized = true;
    }

    /**
     * The dispatch() guard: worker mode only, and only after the lifecycle that registers routes and
     * middleware. Without it a direct dispatch() call could skip that lifecycle.
     *
     * @throws ConfigurationException
     */
    private function assertDispatchable(string $method): void
    {
        if (!\defined('WORKER_MODE') || !WORKER_MODE) {
            throw new ConfigurationException($method . '() is restricted to worker mode. Use matchRoute() for standard requests.');
        }

        if (!$this->coreInitialized) {
            throw new ConfigurationException('Core not initialized. The full module lifecycle (matchRoute) must complete before worker dispatch.');
        }
    }
}
