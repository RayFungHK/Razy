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

namespace Razy;

use Closure;
use Razy\Contract\DistributorInterface;
use Razy\Error\ErrorReporter;
use Throwable;

/**
 * Class EventEmitter.
 *
 * Facilitates event-driven communication between modules within a Distributor.
 * When a module calls {@see Controller::trigger()}, registered <strong>observers</strong> run
 * immediately (prepare / side effects). {@see resolve()} then dispatches <strong>listeners</strong>
 * (broadcast), collects responses, and optionally invokes a per-listener callback.
 *
 * @class EventEmitter
 *
 * @method EventEmitter bind(DistributorInterface $distributor)
 */
class EventEmitter
{
    /** @var array<mixed> Collected responses from event listeners after resolve() */
    private array $responses = [];

    /** @var bool Contain a throwing listener instead of calling its __onError() hook */
    private bool $isolated = false;

    /** @var list<array{source: string, event: string, listener: string, slot: int, error: Throwable, error_id: string}> Listener failures of the last resolve() */
    private array $failures = [];

    /**
     * API constructor.
     *
     * @param DistributorInterface $distributor
     * @param Module $module
     * @param string $event
     * @param Closure|null $callback
     */
    public function __construct(private readonly DistributorInterface $distributor, private readonly Module $module, private readonly string $event, private readonly ?Closure $callback = null)
    {
    }

    /**
     * Get all responses from listeners after the event is resolved.
     *
     * @return array
     */
    public function getAllResponse(): array
    {
        return $this->responses;
    }

    /**
     * Contain a throwing listener (opt-in; the default is unchanged).
     *
     * By default a listener that throws goes to its controller's `__onError()` hook, and the
     * default hook replaces the caller's buffered response with an error page; a hook that
     * rethrows stops the remaining listeners. That default is what a consumer may rely on to
     * fail closed, so it stays.
     *
     * Isolated, each listener runs on its own: a throw (any Throwable; not `exit()` or an engine fatal) is reported through
     * {@see ErrorReporter} with the listener's module code and the event, that listener's
     * slot in {@see getAllResponse()} is null (the callback still sees null), `__onError()`
     * is not called, the response is not touched and the other listeners run in order.
     * Each listener runs in its own output buffer: its output reaches the caller's buffer when
     * it returns and is dropped when it throws, so a `flush()` inside it is held until then and all of
     * its output is held in memory until it returns. Only buffers the listener opens are managed
     * (one it marks non-removable stays open; closing more buffers than it opened is not undone).
     *
     * Known limits: a nested `trigger()` inside an isolated listener that does not opt in still goes
     * to `__onError()`, and its error page is appended to the caller's body (the default hook
     * clears only the top buffer, the listener's own); isolate the inner emitter too. `slot` in
     * {@see getFailures()} is valid only when `resolve()` returns: if the per-listener callback
     * throws after a failure, `resolve()` exits before that response is appended.
     * {@see getFailures()} lists what failed. An exception thrown by the callback itself
     * is the caller's and still propagates.
     *
     * @param bool $on Pass false to restore the default
     *
     * @return $this
     */
    public function isolate(bool $on = true): self
    {
        $this->isolated = $on;

        return $this;
    }

    /**
     * Listeners that failed in the last resolve() (empty for a default one), in dispatch order.
     * `slot` is the index of the listener's entry in {@see getAllResponse()}, which tells a
     * failed slot from a listener that returned null.
     *
     * @return list<array{source: string, event: string, listener: string, slot: int, error: Throwable, error_id: string}>
     */
    public function getFailures(): array
    {
        return $this->failures;
    }

    /**
     * Resolve the event listener.
     *
     * @param mixed ...$args The arguments will pass to the callback
     *
     * @throws Throwable
     *
     * @return $this
     */
    public function resolve(...$args): self
    {
        // O(1) lookup via centralized listener index instead of O(n) full module scan
        $sourceCode = $this->module->getModuleInfo()->getCode();
        $listeners = $this->distributor->getRegistry()->getEventListeners($sourceCode, $this->event);
        $this->failures = [];

        foreach ($listeners as $module) {
            $listenerCode = $module->getModuleInfo()->getCode();
            // Fire the event on the listening module and collect the result
            if ($this->isolated) {
                $outcome = $module->fireEventIsolated($sourceCode, $this->event, $args);
                $result = $outcome['value'];
                if (null !== $outcome['error']) {
                    $this->recordFailure($sourceCode, $listenerCode, $outcome['error']);
                }
            } else {
                $result = $module->fireEvent($sourceCode, $this->event, $args);
            }
            // Invoke the optional callback with the result and the responding module code
            $this->callback?->call($this->module, $result, $listenerCode);
            $this->responses[] = $result;
        }

        return $this;
    }

    /**
     * Report a contained listener failure and remember it.
     *
     * The first log line names the listener module and the event; the exception goes through
     * {@see ErrorReporter::report()} under the same error id, so one id finds both.
     */
    private function recordFailure(string $sourceCode, string $listenerCode, Throwable $error): void
    {
        $errorId = ErrorReporter::newErrorId();
        ErrorReporter::warn(\sprintf('[%s] event listener `%s` failed on `%s:%s` and was isolated', $errorId, $listenerCode, $sourceCode, $this->event));
        ErrorReporter::report($error, ['event' => $this->event, 'source_module' => $sourceCode, 'listener_module' => $listenerCode], $errorId);
        $this->failures[] = ['source' => $sourceCode, 'event' => $this->event, 'listener' => $listenerCode, 'slot' => \count($this->responses), 'error' => $error, 'error_id' => $errorId];
    }
}
