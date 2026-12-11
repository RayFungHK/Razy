<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Razy;

use Closure;
use InvalidArgumentException;
use Razy\Contract\MiddlewareInterface;
use Razy\Distributor\RouteDispatcher;
use Razy\Routing\ReservedRouteRegistrar;
use Razy\Routing\RouteGroup;
use Razy\Util\PathUtil;
use Throwable;

/**
 * Agent acts as the public interface for module initialization and configuration.
 *
 * During the __onInit lifecycle event, the Controller receives an Agent instance
 * to register routes, API commands, bridge commands, event listeners, shadow routes,
 * and scripts. It delegates all registration calls to the underlying Module instance.
 *
 * @class Agent
 *
 * @license MIT
 */
class Agent
{
    use Bridge\ServesBridgeHttp;

    /**
     * Default readiness gate for this module's routes (dossier
     * MODULE-LIFECYCLE.md L3). Once set, every route registered afterwards
     * without its own gate gets it — the module-wide form of
     * `Route::ready(...)`, typically `readyRoutes('self')` for a module that
     * declares migrations (its own schema gates its own screens).
     */
    private string $defaultReadyGate = '';

    public function __construct(private readonly Module $module)
    {
    }

    /**
     * Register an API command.
     *
     * @param array|string $command An array of API command or the API command will register
     * @param string|null $path The path of the closure file
     *
     * @return $this Fluent interface
     *
     * @throws Throwable
     */
    public function addAPICommand(mixed $command, ?string $path = null): static
    {
        if (\is_array($command)) {
            // Batch registration: recursively register each command => path pair
            foreach ($command as $_command => $_path) {
                if (\is_string($_path)) {
                    $this->addAPICommand($_command, $_path);
                }
            }
        } else {
            $command = \trim($command);
            // Validate command name: optional '#' prefix, starts with letter, then word chars
            if (1 !== \preg_match('/^#?[a-z]\w*$/i', $command)) {
                throw new InvalidArgumentException('Invalid command name format');
            }

            $this->module->addAPICommand($command, $path);
        }

        return $this;
    }

    /**
     * Bind a controller method name to a closure file path for internal {@code $this} calls.
     *
     * Unlike {@see addAPICommand()}, bindings are <strong>not</strong> exposed to other modules
     * via {@code api('module')->method()}. They are resolved only through {@see Controller::__call()}
     * when a bound closure invokes {@code $this->method(...)} on the same controller.
     *
     * Use {@see addAPICommand()} for cross-module API surface; use {@code bind()} for helpers that
     * should stay module-internal. Register both when a handler must support internal and external
     * calls (the {@code #command} prefix on {@see addAPICommand()} is shorthand for that pair).
     *
     * @param array|string $method Method name, or map of method =&gt; closure path
     * @param string|null $path Closure path relative to {@code controller/} (required when {@code $method} is string)
     *
     * @return $this Fluent interface
     *
     * @throws InvalidArgumentException
     */
    public function bind(mixed $method, ?string $path = null): static
    {
        if (\is_array($method)) {
            foreach ($method as $_method => $_path) {
                if (\is_string($_path)) {
                    $this->bind($_method, $_path);
                }
            }
        } else {
            $method = \trim($method);
            if (1 !== \preg_match('/^[a-z]\w*$/i', $method)) {
                throw new InvalidArgumentException('Invalid bind method name format');
            }
            if ($path === null || \trim($path) === '') {
                throw new InvalidArgumentException('Bind path must be a non-empty string');
            }

            $this->module->bind($method, $path);
        }

        return $this;
    }

    /**
     * Register a bridge command for cross-distributor communication.
     * Bridge commands are separate from API commands - they are exposed to external distributors.
     *
     * @param array|string $command An array of bridge commands or single command name
     * @param string|null $path The path of the closure file
     *
     * @return $this Fluent interface
     *
     * @throws Throwable
     */
    public function addBridgeCommand(mixed $command, ?string $path = null): static
    {
        if (\is_array($command)) {
            // Batch registration: recursively register each bridge command => path pair
            foreach ($command as $_command => $_path) {
                if (\is_string($_path)) {
                    $this->addBridgeCommand($_command, $_path);
                }
            }
        } else {
            $command = \trim($command);
            // Validate: must start with a letter, followed by word characters (no '#' prefix unlike API commands)
            if (1 !== \preg_match('/^[a-z]\w*$/i', $command)) {
                throw new InvalidArgumentException('Invalid bridge command name format');
            }

            $this->module->addBridgeCommand($command, $path);
        }

        return $this;
    }

    /**
     * Define a dist-wide authorization ability (AUTHZ-RAIL).
     *
     * The predicate receives the routed context (module, route, method,
     * params...) and returns bool — it reads the MODULE's own session/
     * permission shape, so the framework never crosses a module boundary
     * (RZ-017 intact). Routes reference the ability by name:
     * `(new Route('users'))->can('user.manage')`. Undefined names fail CLOSED at request
     * time. Register in __onInit, or in __onLoad when the dist uses compiled_boot (`compile` refuses it in __onInit).
     *
     * @param string $ability ability name (e.g. "user.manage")
     * @param callable $check fn(array $context): bool
     *
     * @return $this Fluent interface
     *
     * @throws Throwable
     */
    public function addAuthzAbility(string $ability, callable $check): static
    {
        $this->module->addAuthzAbility($ability, $check(...));

        return $this;
    }

    /**
     * RZ-06: register how this dist finds the request's principal.
     *
     * Return a Principal for valid credentials or null for signed-out, invalid,
     * or expired credentials. Throw only for outages, which yield 503 on a
     * `Route::can()` route. A null result at the gate yields 401 (an HTML GET
     * redirects when dist.php configures `'authz' => ['login_url' => '/login']`).
     * The gate refreshes an earlier lookup unless it already failed this request.
     * Ability predicates receive `$context['principal']`. One module per dist
     * owns the resolver (register in __onLoad under compiled_boot).
     *
     * @param callable $resolver fn(array $context): ?\Razy\Authz\Principal
     */
    public function identity(callable $resolver): static
    {
        $this->module->setIdentityResolver($resolver(...));

        return $this;
    }

    /**
     * RZ-13: add a readiness check to this dist's `GET /_razy/ready` probe.
     *
     * The check returns true (or nothing) when the dependency is usable and
     * returns false or throws when it is not. It is registered as
     * `<module code>:<name>` and runs on every probe, so keep it cheap
     * (`SELECT 1`) and give network calls a short timeout. A failing
     * critical check makes the probe answer 503; a non-critical one only
     * reports `degraded`. Register in __onLoad when the dist uses
     * compiled_boot (a compiled boot does not re-run __onInit).
     *
     * @param string $name Check name (letters, digits, `._/:-`)
     * @param callable $check fn(): bool|void
     * @param bool $critical Whether a failure fails readiness (503)
     */
    public function addHealthCheck(string $name, callable $check, bool $critical = true): static
    {
        $this->module->addHealthCheck($name, $check(...), $critical);

        return $this;
    }

    /**
     * RZ-12: add a request resolver to this dist's resolver stage.
     *
     * It runs on every request after the lifecycle is ready and the session
     * is started, before the route table: look up the host or tenant (I/O is
     * fine here, unlike __onInit), record it with `$request->set()`, and
     * return null to route the request, or a Response (404, redirect, …) to
     * end it. Register in __onLoad when the dist uses compiled_boot (a
     * compiled boot does not re-run __onInit). One resolver per module.
     *
     * @param callable $resolver fn(\Razy\Http\RequestContext $request): ?\Razy\Http\Response
     *
     * @return $this Fluent interface
     */
    public function resolveRequest(callable $resolver): static
    {
        $this->module->addRequestResolver($resolver(...));

        return $this;
    }

    /**
     * RZ-06: replace how this dist answers authz refusals (401, 403 and 503).
     * The renderer receives a Refusal and writes the response itself (register in __onLoad under compiled_boot).
     *
     * @param callable $renderer fn(\Razy\Authz\Refusal $refusal): void
     *
     * @return $this Fluent interface
     */
    public function onAuthzDenied(callable $renderer): static
    {
        $this->module->setAuthzDenialRenderer($renderer(...));

        return $this;
    }

    /** RZ-56: fn(RequestContext): Response answers a route miss as 404; no handler keeps Error::show404(). */
    public function onNotFound(callable $handler): static
    {
        $this->module->setNotFoundHandler($handler(...));

        return $this;
    }

    /**
     * Register a listener for an event ({@code vendor/module:event_name}).
     *
     * The module code is the <strong>emitter</strong> (who calls {@see Controller::trigger()} with a bare
     * {@code event_name}). To hear your own module's events, pass your own code (e.g. {@code acme/chat:registry.register}
     * when {@code trigger('registry.register')} runs on chat).
     *
     * @param array|string $event Emitter {@code module_code:event_name}, or map of qualified event =&gt; handler path
     * @param string|Closure|null $path Closure file path relative to {@code controller/}
     *
     * @return bool|array True if the emitter module is loaded
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function listen(mixed $event, null|string|callable $path = null): bool|array
    {
        if (\is_array($event)) {
            $results = [];
            foreach ($event as $_event => $_path) {
                $results[$_event] = $this->listen($_event, $_path);
            }
            return $results;
        }

        $event = \trim($event);
        // Parts-read, not list-destructure: a bare event name (no ':') must
        // reach the clean throw below WITHOUT first emitting an
        // "Undefined array key 1" warning (PHPUnit 11.5 counts source
        // notices as suite warnings — exit 1 — and CI reads that as red).
        $parts = \explode(':', $event, 2);
        $moduleCode = $parts[0];
        $eventName = $parts[1] ?? '';
        if (!\preg_match(ModuleInfo::REGEX_MODULE_CODE, $moduleCode)
            || !\preg_match('/^[a-z]\w*(\.[a-z][\w-]*)*$/i', $eventName)) {
            throw new InvalidArgumentException('Invalid event name format');
        }

        if (\is_callable($path)) {
            $path = $path(...);
        }

        return $this->module->listen($moduleCode . ':' . $eventName, $path);
    }

    /**
     * Observe an emitter event ({@code vendor/module:event_name}) — runs when the emitter calls
     * {@see Controller::trigger()} (before {@see EventEmitter::resolve()}). Use for prepare / warm-up;
     * use {@see listen()} to participate in the broadcast with payload.
     *
     * @param array|string $event Emitter {@code module_code:event_name}, or map of qualified event =&gt; handler path
     * @param string|Closure|null $path Closure file path relative to {@code controller/}
     *
     * @return bool|array True if the emitter module is loaded
     */
    public function observe(mixed $event, null|string|callable $path = null): bool|array
    {
        if (\is_array($event)) {
            $results = [];
            foreach ($event as $_event => $_path) {
                $results[$_event] = $this->observe($_event, $_path);
            }
            return $results;
        }

        $event = \trim($event);
        // Same parts-read as listen(): no list-destructure warning before the throw.
        $parts = \explode(':', $event, 2);
        $moduleCode = $parts[0];
        $eventName = $parts[1] ?? '';
        if (!\preg_match(ModuleInfo::REGEX_MODULE_CODE, $moduleCode)
            || !\preg_match('/^[a-z]\w*(\.[a-z][\w-]*)*$/i', $eventName)) {
            throw new InvalidArgumentException('Invalid event name format');
        }

        if (\is_callable($path)) {
            $path = $path(...);
        }

        return $this->module->observe($moduleCode . ':' . $eventName, $path);
    }

    /**
     * Add a shadow path used to redirect to another module's specified route when the route has matched.
     *
     * @param string $route
     * @param string $moduleCode
     * @param string $path
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function addShadowRoute(string $route, string $moduleCode, string $path = ''): static
    {
        $moduleCode = \trim($moduleCode);
        $route = \trim($route);
        $path = \trim($path);
        if (!$path) {
            $path = $route;
        }

        if ($moduleCode === $this->module->getModuleInfo()->getCode()) {
            throw new InvalidArgumentException('You cannot add a shadow route');
        }

        $this->module->addShadowRoute($route, $moduleCode, $path);
        return $this;
    }

    /**
     * Register a script route that executes after the main route handler completes.
     *
     * @param array|string $route The script route path or an array of route => path pairs
     * @param string|Route|array|null $path The path to the closure file, a Route entity, or nested array
     *
     * @return $this Fluent interface
     *
     * @throws InvalidArgumentException
     */
    public function addScript($route, $path = null): self
    {
        return $this->addRoutePath('Script', $route, $path);
    }

    /**
     * Add a route by given nested array, each level equal as the URL path and the folder level.
     * For example, if there is an array contains 3 level with `1`, `2`, `3` and the `3` has a value `test`, the path
     * of domain.com/module/1/2/3 will link to ./controller/1/2/3/test.php closure file.
     *
     * @param mixed $route The path of the route based on the module code
     * @param mixed|null $path
     *
     * @return $this Fluent interface
     *
     * @throws Throwable
     */
    public function addLazyRoute(mixed $route, mixed $path = null): static
    {
        return $this->addRoutePath('LazyRoute', $route, $path);
    }

    /**
     * Gate every subsequently registered route of this module on a module's
     * readiness (dossier MODULE-LIFECYCLE.md L3). `'self'` gates on this
     * module — the module-wide answer to "don't serve screens whose tables
     * do not exist yet"; a `'vendor/module'` code gates on a peer.
     * Individual routes may still declare their own `Route::ready(...)`,
     * which wins. Script routes (CLI) are never gated.
     *
     * @param string $moduleCode 'self' or a 'vendor/module' code
     *
     * @return $this Fluent interface
     */
    public function readyRoutes(string $moduleCode = 'self'): static
    {
        $this->defaultReadyGate = \trim($moduleCode);

        return $this;
    }

    /**
     * Put the callable into the list to wait for execute until other specified modules has ready.
     *
     * @param string $moduleCode
     * @param callable $caller
     */
    public function await(string $moduleCode, callable $caller): static
    {
        $this->module->await($moduleCode, $caller(...));

        return $this;
    }

    /**
     * Get the thread manager for this module.
     */
    public function thread(): ThreadManager
    {
        return $this->module->getThreadManager();
    }

    /**
     * Add a route by the string of route, the regular route will be matched in URL query routing in priority.
     * You can use parentheses to enclose the string and pass to the closure function if the route is matched.
     * Also, you can use the following words to capture specified characters:
     * :a Match any characters
     * :d Match any digit characters, 0-9
     * :D Match any non-digit characters
     * :w Match any alphabet characters, a-zA-Z
     * :W Match any non-alphabet characters
     * :[\w\d-@*] Match the characters by the regex expression string
     * Add {min,max} to capture specified length of the string, the max value can be ignored such as {3,} to match 0 to
     * 3 length string or {5} to match fixed 5 length string.
     *
     * @param mixed $route An array of route set or a string of route. The string of route will be matched as a regular
     *                     expression
     * @param string|Route|null $path The path of the closure file or a Route entity
     *
     * @return $this Fluent interface
     *
     * @throws Throwable
     */
    public function addRoute(mixed $route, mixed $path = null): static
    {
        if (\is_array($route)) {
            // Batch registration: iterate route => closure path pairs
            foreach ($route as $_route => $_method) {
                if (\is_string($_method) || $_method instanceof Route) {
                    $this->addRoute($_route, $_method);
                }
            }
        } else {
            if (!\is_string($path) && !($path instanceof Route)) {
                throw new InvalidArgumentException('The route must be a string or a Route entity');
            }

            $route = \trim($route);
            if (\is_string($path)) {
                // Normalize the closure file path separators
                $path = \trim(PathUtil::tidy($path, false, '/'), '/');
                $method = $path;
            } else {
                // Extract closure path from the Route entity
                $method = $path->getClosurePath();
            }

            // Only register if the resolved closure path is non-empty
            if (\strlen($method) > 0 && ($path instanceof Route || \strlen($path) > 0)) {
                $this->module->addRoute($route, $path);
            }
        }

        return $this;
    }

    /**
     * Register middleware for all routes of the current module.
     *
     * Module-level middleware runs after global middleware but before
     * route-level middleware. Call this in __onLoad, or in __onInit for a class
     * built as `new X()` and not configured afterwards: a compiled boot does
     * not re-run __onInit, so `compile` refuses what else it sees there (web-only: __onLoad).
     *
     * Example:
     * ```php
     * // In __onInit or __onLoad:
     * $agent->middleware(new AuthMiddleware(), new CorsMiddleware());
     *
     * // Or with closures, in __onLoad:
     * $agent->middleware(function(array $ctx, Closure $next) {
     *     // pre-processing
     *     $result = $next($ctx);
     *     // post-processing
     *     return $result;
     * });
     * ```
     *
     * @param MiddlewareInterface|Closure ...$middleware One or more middleware
     *
     * @return $this Fluent interface
     */
    public function middleware(MiddlewareInterface|Closure ...$middleware): static
    {
        $this->module->addModuleMiddleware(...$middleware);
        return $this;
    }

    /**
     * Register a group of routes with shared prefix, middleware, and name prefix.
     *
     * The callback receives a RouteGroup instance for defining routes within
     * the group. Groups can be nested for hierarchical URL structures.
     *
     * Example:
     * ```php
     * $agent->group('/api/v1', function (RouteGroup $group) {
     *     $group->middleware(new AuthMiddleware());
     *     $group->namePrefix('api.');
     *     $group->addRoute('/users', 'api/users');
     *     $group->addRoute('/posts', 'api/posts');
     *
     *     $group->group('/admin', function (RouteGroup $sub) {
     *         $sub->middleware(new AdminMiddleware());
     *         $sub->addRoute('/dashboard', 'admin/dashboard');
     *     });
     * });
     * ```
     *
     * @param string $prefix URL prefix for the group
     * @param Closure $callback fn(RouteGroup $group): void
     *
     * @return $this Fluent interface
     */
    public function group(string $prefix, Closure $callback): static
    {
        $group = new RouteGroup($prefix);
        $callback($group);

        foreach ($group->resolve() as $entry) {
            $registrar = 'add' . $entry['routeType'];
            $this->$registrar($entry['path'], $entry['handler']);
        }

        return $this;
    }

    /**
     * Reserve a site-level URL segment for this module (e.g. {@code api} → {@code /api/*}, not {@code /{alias}/api/*}).
     *
     * @param string $segment Reserved path segment declared in dist.php {@code reserve} (e.g. {@code api})
     */
    public function reserve(string $segment): ReservedRouteRegistrar
    {
        $segment = \trim($segment, '/');
        if ($segment === '' || 1 !== \preg_match('/^[a-z]\w*$/i', $segment)) {
            throw new InvalidArgumentException('Invalid reserved route segment');
        }

        return new ReservedRouteRegistrar($this, $segment);
    }

    /**
     * @internal Used by {@see ReservedRouteRegistrar}
     */
    public function addReservedRoutePath(string $segment, mixed $route, mixed $path = null): static
    {
        return $this->addRoutePath('Route', $route, $path, '/' . \trim($segment, '/'));
    }

    /**
     * Internal helper to register a route, lazy route, or script path.
     *
     * Handles scalar, array, and nested array formats for route definitions.
     * Nested arrays allow defining hierarchical routes where each level corresponds
     * to a URL path segment and folder level.
     *
     * @param string $type The registration type ('Route', 'LazyRoute', or 'Script')
     * @param mixed $route The route path or array of route => path pairs
     * @param mixed $path The closure file path, Route entity, or nested definition
     *
     * @return $this Fluent interface
     *
     * @throws InvalidArgumentException
     */
    private function addRoutePath(string $type, mixed $route, mixed $path = null, string $urlPrefix = ''): static
    {
        if (\is_array($route)) {
            foreach ($route as $_route => $_method) {
                $this->addRoutePath($type, $_route, $_method, $urlPrefix);
            }
        } else {
            if (!\is_string($route)) {
                throw new InvalidArgumentException('The route must be a string or an array');
            }
            $route = \trim($route);

            if (\is_string($path) || $path instanceof Route) {
                if (\is_string($path)) {
                    $path = \trim(PathUtil::tidy($path, false, '/'), '/');
                }
                $path = $this->applyDefaultReadyGate($type, $path);
                $registerRoute = [$this->module, 'add' . $type];
                \call_user_func_array($registerRoute, [
                    $this->qualifyRoutePathForRegistration($type, $route, $urlPrefix),
                    $path,
                ]);
            } elseif (\is_array($path)) {
                // Recursively expand nested route arrays into flat route registrations.
                // '@self' key maps the current level's path to a closure without appending a sub-path.
                //
                // HTTP method prefixes (e.g. 'POST api', 'GET|POST form') are supported at
                // any nesting level — both directory keys and leaf keys. The method prefix is
                // stripped before joining path segments and re-prepended to the final route,
                // so the file-system handler path stays clean.
                $extendRoute = function (array $routeSet, string $relativePath = '', string $inheritedMethod = '*') use (&$extendRoute, $type, $urlPrefix) {
                    foreach ($routeSet as $node => $path) {
                        // Detect and strip HTTP method prefix from the key
                        [$nodeMethod, $cleanNode] = RouteDispatcher::parseMethodPrefix((string) $node);

                        // Child inherits the method constraint from its parent unless
                        // it declares its own (non-wildcard) method prefix.
                        $effectiveMethod = ($nodeMethod !== '*') ? $nodeMethod : $inheritedMethod;

                        if (\is_array($path)) {
                            // Recurse into sub-directory level
                            $extendRoute($path, PathUtil::append($relativePath, $cleanNode), $effectiveMethod);
                        } else {
                            $path = \trim($path);
                            if (\strlen($path) > 0) {
                                // '@self' references the current directory level itself
                                $routePath = ($cleanNode === '@self') ? $relativePath : PathUtil::append($relativePath, $cleanNode);

                                // Re-prepend the method prefix so Module::addLazyRoute / addRoute
                                // can parse it via RouteDispatcher::parseMethodPrefix().
                                if ($effectiveMethod !== '*') {
                                    $routePath = $effectiveMethod . ' ' . $routePath;
                                }

                                $registerRoute = [$this->module, 'add' . $type];
                                \call_user_func_array($registerRoute, [
                                    $this->qualifyRoutePathForRegistration($type, $routePath, $urlPrefix),
                                    $this->applyDefaultReadyGate($type, PathUtil::append($relativePath, $path)),
                                ]);
                            }
                        }
                    }
                };

                // Strip method prefix from the top-level route key so the
                // relative path used for file resolution stays clean.
                [$topMethod, $cleanRoute] = RouteDispatcher::parseMethodPrefix($route);
                $extendRoute($path, $cleanRoute, $topMethod);
            }
        }

        return $this;
    }

    /**
     * Apply the module's default readiness gate (set via `readyRoutes()`) to
     * a route path — wrapping plain string paths in a Route entity only when
     * a gate is actually owed. An explicit `Route::ready(...)` always wins.
     */
    private function applyDefaultReadyGate(string $type, mixed $path): mixed
    {
        if ($this->defaultReadyGate === '' || $type === 'Script') {
            return $path;
        }

        if (!$path instanceof Route) {
            $path = new Route((string) $path);
        }

        if (!$path->hasReadyGate()) {
            $path->ready($this->defaultReadyGate);
        }

        return $path;
    }

    /**
     * Apply a reserved URL prefix ({@code /api}) to standard route keys before registration.
     */
    private function qualifyRoutePathForRegistration(string $type, string $routePath, string $urlPrefix): string
    {
        if ($type !== 'Route' || $urlPrefix === '') {
            return $routePath;
        }

        [$method, $cleanPath] = RouteDispatcher::parseMethodPrefix($routePath);
        $qualified = PathUtil::tidy(PathUtil::append($urlPrefix, $cleanPath), false, '/');

        return $method !== '*' ? $method . ' ' . $qualified : $qualified;
    }
}
