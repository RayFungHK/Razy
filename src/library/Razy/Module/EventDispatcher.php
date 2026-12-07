<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Extracted from Module god class (Phase 2.2).
 * Manages event listener registration and dispatching within a module.
 *
 *
 * @license MIT
 */

namespace Razy\Module;

use Closure;
use Razy\Contract\EventDispatcherInterface;
use Razy\Controller;
use Razy\Exception\ModuleException;
use Throwable;

/**
 * Manages event listener registration and dispatching for a module.
 *
 * Events follow the format 'vendor/module:event_name'. When an event is fired,
 * the registered closure (or direct controller method) is invoked.
 */
class EventDispatcher implements EventDispatcherInterface
{
    /** @var array<string, array<string, string|Closure>> Event listeners grouped by module code */
    private array $events = [];

    /** @var array<string, array<string, string|Closure>> Observers (trigger-phase) grouped by emitter module code */
    private array $observers = [];

    /**
     * Remove the top output buffer (flush or clean); an output callback may throw.
     *
     * @throws Throwable
     */
    private static function endBuffer(bool $keep): void
    {
        $keep ? @\ob_end_flush() : @\ob_end_clean();
    }

    /**
     * Close every output buffer above `$level`, passing its content down or dropping it.
     *
     * Never spins: it stops as soon as PHP refuses to remove a buffer (a non-removable one,
     * which stays open), whatever an error handler or an output callback does. Dropping never
     * throws; a callback that throws while flushing (its buffer is gone) goes to the caller's catch.
     */
    private static function closeBuffers(int $level, bool $keep): void
    {
        while (($before = \ob_get_level()) > $level) {
            try {
                self::endBuffer($keep);
            } catch (Throwable $exception) {
                // a callback throw while flushing (buffer gone) goes to the caller's catch; a
                // throw from the notice PHP raises for a buffer it refuses to remove is not one
                if ($keep && \ob_get_level() < $before) {
                    throw $exception;
                }
            }
            if (\ob_get_level() >= $before) {
                return;
            }
        }
    }

    /**
     * Register a listener for an event from another module.
     *
     * @param string $event Event name in format 'vendor/module:event_name'
     * @param string|Closure $path Closure or path to closure file
     *
     * @throws ModuleException If the event is already registered
     */
    public function listen(string $event, string|Closure $path): void
    {
        // Parse "vendor/module:event_name" into module code and event name
        [$moduleCode, $eventName] = \explode(':', $event);
        if (!isset($this->events[$moduleCode])) {
            $this->events[$moduleCode] = [];
        }

        if (\array_key_exists($eventName, $this->events[$moduleCode])) {
            throw new ModuleException('The event `' . $eventName . '` is already registered.');
        }
        $this->events[$moduleCode][$eventName] = $path;
    }

    /**
     * Register an observer for an emitter event (runs when the emitter calls {@see Controller::trigger()}, before {@see EventEmitter::resolve()}).
     *
     * @param string $event Event name in format 'vendor/module:event_name'
     * @param string|Closure $path Closure or path to closure file
     *
     * @throws ModuleException If the observer is already registered
     */
    public function observe(string $event, string|Closure $path): void
    {
        [$moduleCode, $eventName] = \explode(':', $event);
        if (!isset($this->observers[$moduleCode])) {
            $this->observers[$moduleCode] = [];
        }

        if (\array_key_exists($eventName, $this->observers[$moduleCode])) {
            throw new ModuleException('The observer `' . $eventName . '` is already registered.');
        }
        $this->observers[$moduleCode][$eventName] = $path;
    }

    /**
     * Check if this module is listening for a specific event.
     *
     * @param string $moduleCode The source module code
     * @param string $event The event name
     *
     * @return bool True if listening
     */
    public function isEventListening(string $moduleCode, string $event): bool
    {
        return isset($this->events[$moduleCode]) && \array_key_exists($event, $this->events[$moduleCode]);
    }

    /**
     * Check if this module is observing a specific emitter event.
     */
    public function isEventObserving(string $moduleCode, string $event): bool
    {
        return isset($this->observers[$moduleCode]) && \array_key_exists($event, $this->observers[$moduleCode]);
    }

    /**
     * Fire an event, invoking the registered listener.
     *
     * If the listener is a string path, it resolves to either a direct controller method
     * or a closure file loaded via the ClosureLoader. If it's a Closure, it's invoked directly.
     * A throw goes to the controller's __onError() hook (by default the error page).
     *
     * @param string $moduleCode The source module code
     * @param string $event The event name
     * @param array $args The arguments to pass to the listener
     * @param Controller $controller The module's controller
     * @param ClosureLoader $closureLoader The closure loader for resolving paths
     *
     * @return mixed The listener's return value, or null
     */
    public function fireEvent(string $moduleCode, string $event, array $args, Controller $controller, ClosureLoader $closureLoader): mixed
    {
        $result = null;

        try {
            $result = $this->invokeListener($moduleCode, $event, $args, $controller, $closureLoader);
        } catch (Throwable $exception) {
            $controller->__onError($event, $exception);
        }

        return $result;
    }

    /**
     * Fire an event and contain a throw: no __onError() call, no error page.
     *
     * The listener runs in its own output buffer. On success whatever it printed (and any
     * buffer it left open) passes through to the caller's buffer in order; on a throw the
     * partial output is dropped and the buffer level is restored, so the caller's response
     * is untouched. A `flush()` inside the listener is therefore held until it returns, and all of
     * its output is held in memory until then. Only buffers the listener opens are managed; one it marks
     * non-removable stays open.
     * `exit()` and engine fatals are not Throwables and are not contained.
     *
     * The caller (EventEmitter in isolated mode) reports the error and moves on
     * to the next listener; the listener's slot is null.
     *
     * @return array{value: mixed, error: ?Throwable}
     */
    public function fireEventIsolated(string $moduleCode, string $event, array $args, Controller $controller, ClosureLoader $closureLoader): array
    {
        $level = \ob_get_level();
        \ob_start();

        try {
            $value = $this->invokeListener($moduleCode, $event, $args, $controller, $closureLoader);
            self::closeBuffers($level, true);

            return ['value' => $value, 'error' => null];
        } catch (Throwable $exception) {
            self::closeBuffers($level, false);

            return ['value' => null, 'error' => $exception];
        }
    }

    /**
     * Invoke a registered observer (trigger phase; return value is discarded).
     *
     * @param string $moduleCode The source module code
     * @param string $event The event name
     * @param array $args Arguments (empty array when announced from {@see Controller::trigger()})
     *
     * @return mixed The observer's return value, or null
     */
    public function fireObserver(string $moduleCode, string $event, array $args, Controller $controller, ClosureLoader $closureLoader): mixed
    {
        $result = null;

        try {
            if (isset($this->observers[$moduleCode]) && \array_key_exists($event, $this->observers[$moduleCode])) {
                $path = $this->observers[$moduleCode][$event];
                if (\is_string($path)) {
                    $closure = null;
                    if (!\str_contains($event, '/') && \method_exists($controller, $event)) {
                        $closure = [$controller, $event];
                    } elseif (($closure = $closureLoader->getClosure($path, $controller)) !== null) {
                        $closure = $closure->bindTo($controller);
                    }

                    if ($closure) {
                        $result = \call_user_func_array($closure, $args);
                    }
                } else {
                    $result = \call_user_func_array($path, $args);
                }
            }
        } catch (Throwable $exception) {
            $controller->__onError($event, $exception);
        }

        return $result;
    }

    /**
     * COMPILE-ON-DEPLOY (M2): raw registration tables for the deploy-time
     * dump (BootCompiler). Closures in these tables are the compiler's
     * refusal signal, never silently dropped.
     */
    public function getRegistrations(): array
    {
        return ['events' => $this->events, 'observers' => $this->observers];
    }

    /**
     * Reset all event listeners (used in worker mode between requests).
     */
    public function reset(): void
    {
        $this->events = [];
        $this->observers = [];
    }

    /**
     * Resolve and call the registered listener; an exception propagates.
     */
    private function invokeListener(string $moduleCode, string $event, array $args, Controller $controller, ClosureLoader $closureLoader): mixed
    {
        if (!isset($this->events[$moduleCode]) || !\array_key_exists($event, $this->events[$moduleCode])) {
            return null;
        }

        $path = $this->events[$moduleCode][$event];
        if (!\is_string($path)) {
            // Closure path: invoke directly as a callable
            return \call_user_func_array($path, $args);
        }

        // String path: try direct controller method first, then load closure file
        $closure = null;
        if (!\str_contains($event, '/') && \method_exists($controller, $event)) {
            $closure = [$controller, $event];
        } elseif (($closure = $closureLoader->getClosure($path, $controller)) !== null) {
            $closure = $closure->bindTo($controller);
        }

        return $closure ? \call_user_func_array($closure, $args) : null;
    }
}
