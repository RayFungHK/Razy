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

namespace Razy\Distributor;

use Closure;
use InvalidArgumentException;
use Razy\Contract\MiddlewareInterface;
use Razy\Exception\HttpException;
use Razy\Exception\RedirectException;
use Razy\Http\Headers;
use Razy\Module;
use Razy\Module\ModuleStatus;
use Razy\Route;
use Razy\RuntimeMode;
use Razy\Util\PathUtil;
use Razy\Util\StringUtil;
use RuntimeException;
use Throwable;

/**
 * Class RouteDispatcher.
 *
 * Handles route registration (standard, lazy, shadow, CLI script) and URL matching/dispatching.
 *
 * Extracted from the Distributor god class to follow Single Responsibility Principle.
 *
 * @class RouteDispatcher
 */
class RouteDispatcher
{
    /** @var string[] Recognized HTTP methods for route constraints */
    public const VALID_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', '*'];

    /** @var array<string, array> Registered routes keyed by path pattern */
    private array $routes = [];

    /** @var array<string, array> CLI script routes keyed by path */
    private array $CLIScripts = [];

    /** @var array Metadata about the currently matched route */
    private array $routedInfo = [];

    /** @var bool Whether routes need re-sorting before next match */
    private bool $routesDirty = false;

    /**
     * Readiness probe for route `ready` gates (dossier MODULE-LIFECYCLE.md
     * L3): injected by the Distributor as `moduleReady(...)` — the dispatcher
     * never learns how readiness is computed, only that it answers per
     * module code. A gate declared without a probe fails loud and refuses.
     *
     * @var ?callable(string): bool
     */
    private $readinessProbe = null;

    /** @var bool Whether CLI scripts need re-sorting before next match */
    private bool $scriptsDirty = false;

    /** @var array<MiddlewareInterface|Closure> Global middleware applied to all routes */
    private array $globalMiddleware = [];

    /** @var array<string, string> Named routes: name → route key */
    private array $namedRoutes = [];

    /** @var array<string, array<MiddlewareInterface|Closure>> Module-level middleware keyed by module code */
    private array $moduleMiddleware = [];

    /** Module middleware as it stood when the first __onLoad ran (null: none has): what a compiled boot must replay */
    private ?array $initMiddleware = null;

    /**
     * Substitute positional parameters into a route pattern.
     *
     * Replaces each Razy route placeholder (`:d+`, `:a{2,5}`, `:[a-z]+`, etc.)
     * with the corresponding parameter value.
     *
     * @param string $pattern The route pattern (e.g., '/users/:d+/posts/:a+/')
     * @param array $params Positional parameter values
     *
     * @return string The URL with placeholders replaced
     *
     * @throws InvalidArgumentException If there are more placeholders than parameters
     */
    public static function substituteParams(string $pattern, array $params): string
    {
        $paramIndex = 0;
        $paramValues = \array_values($params);
        $paramCount = \count($paramValues);

        $result = \preg_replace_callback(
            '/\\\.(*SKIP)(*FAIL)|:(?:([awdWD])|\[([^\[\]]+)\])(?:\{\d+,?\d*\})?\+?/',
            function ($match) use (&$paramIndex, $paramValues, $paramCount) {
                if ($paramIndex >= $paramCount) {
                    throw new InvalidArgumentException(
                        'Not enough parameters provided for route pattern. '
                        . 'Expected at least ' . ($paramIndex + 1) . ", got {$paramCount}.",
                    );
                }
                return (string) $paramValues[$paramIndex++];
            },
            $pattern,
        );

        return $result;
    }

    /**
     * Pre-compile a route pattern into a regex string.
     *
     * Converts route parameter placeholders (e.g., :a, :d, :[a-z]) into
     * regex capture groups. Called once at registration time instead of
     * on every matchRoute() invocation — P4 optimization.
     *
     * @param string $route The route pattern (e.g., '/users/:d{1,5}/')
     *
     * @return string The compiled regex pattern
     */
    public static function compileRouteRegex(string $route): string
    {
        $compiled = \preg_replace_callback(
            '/\\\.(*SKIP)(*FAIL)|:(?:([awdWD])|(\[[^\[\]]+]))({\d+,?\d*})?/',
            function ($matches) {
                $regex = (\strlen($matches[2] ?? '')) > 0
                    ? $matches[2]
                    : (('a' === $matches[1]) ? '[^/]' : '\\' . $matches[1]);
                return $regex . ((0 !== \strlen($matches[3] ?? '')) ? $matches[3] : '+');
            },
            $route,
        );
        return '/^(' . \preg_replace('/\\\.(*SKIP)(*FAIL)|\//', '\/', $compiled) . ')((?:.+)?)/';
    }

    /**
     * Parse an HTTP method prefix from a route string.
     *
     * Supports the syntax "METHOD /path" where METHOD is a valid HTTP method.
     * Returns an array of [method, cleanRoute]. If no method prefix is found,
     * returns ['*', originalRoute].
     *
     * Examples:
     *   'GET /users'    → ['GET', '/users']
     *   'POST /api'     → ['POST', '/api']
     *   '/users'        → ['*', '/users']
     *   'GET|POST /api' → ['GET|POST', '/api']
     *
     * @param string $route The raw route string
     *
     * @return array{string, string} [method, cleanRoute]
     */
    public static function parseMethodPrefix(string $route): array
    {
        $route = \trim($route);
        if (\preg_match('/^((?:GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)(?:\|(?:GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS))*)\s+(.+)$/i', $route, $matches)) {
            return [\strtoupper($matches[1]), \trim($matches[2])];
        }
        return ['*', $route];
    }

    /** An explicit Route method takes precedence over the registration method. */
    private static function resolveRouteMethod(mixed $path, string $method): string
    {
        if ($path instanceof Route && $path->getMethod() !== '*') {
            $method = $path->getMethod();
        }

        return \strtoupper($method);
    }

    /**
     * Install the readiness probe (Distributor::moduleReady lineage).
     */
    public function setReadinessProbe(callable $probe): static
    {
        $this->readinessProbe = $probe;

        return $this;
    }

    /**
     * Set up a standard route.
     *
     * @param Module $module
     * @param string $route
     * @param mixed $path
     * @param string $method HTTP method constraint ('*' = any)
     */
    public function setRoute(Module $module, string $route, mixed $path, string $method = '*'): static
    {
        $route = PathUtil::tidy($route, true, '/');
        $method = self::resolveRouteMethod($path, $method);
        // Pre-compute path metadata at registration time (avoids per-request overhead)
        $isRedirect = false;
        $redirectAbsolute = false;
        $redirectTarget = '';
        $tidiedPath = null;
        if (\is_string($path)) {
            $tidiedPath = PathUtil::tidy($path, false, '/');
            if (\preg_match('/^r(@?):(.+)/', $tidiedPath, $rmatches)) {
                $isRedirect = true;
                $redirectAbsolute = ($rmatches[1] === '@');
                $redirectTarget = $rmatches[2];
            }
        }

        // Include HTTP method in key to allow same-path routes with different methods
        $routeKey = $method . ':' . $route;
        return $this->storeRoute($routeKey, $path, [
            'module' => $module,
            'module_code' => $module->getModuleInfo()->getCode(),
            'path' => $path,
            'route' => $route,
            'route_path' => $route,
            'type' => 'standard',
            'method' => $method,
            'compiled_regex' => self::compileRouteRegex($route),
            'is_redirect' => $isRedirect,
            'redirect_absolute' => $redirectAbsolute,
            'redirect_target' => $redirectTarget,
            'tidied_path' => $tidiedPath,
            'tidied_route' => PathUtil::tidy('/' . $route, false, '/'),
        ]);
    }

    /**
     * Set up a shadow route that delegates execution to another module.
     *
     * @param Module $module The owning module
     * @param string $route The route path
     * @param Module|null $targetModule The target module to delegate to
     * @param string $path The closure path within the target module
     */
    public function setShadowRoute(Module $module, string $route, ?Module $targetModule, string $path, string $method = '*'): static
    {
        if ($targetModule) {
            $routePath = '/' . PathUtil::tidy(PathUtil::append($module->getModuleInfo()->getAlias(), $route), true, '/');
            $routeKey = \strtoupper($method) . ':' . $routePath;
            $this->routes[$routeKey] = [
                'module' => $module,
                'target' => $targetModule,
                'path' => $path,
                'route' => $route,
                'route_path' => $routePath,
                'type' => 'lazy',
                'method' => \strtoupper($method),
            ];
            $this->routesDirty = true;
        }

        return $this;
    }

    /**
     * Set up a lazy route.
     *
     * @param Module $module The module entity
     * @param string $route The route path string
     * @param string|Route $path The closure path of method (a Route entity may carry a readiness gate)
     */
    public function setLazyRoute(Module $module, string $route, string|Route $path, string $method = '*'): static
    {
        $routePath = '/' . PathUtil::tidy(PathUtil::append($module->getModuleInfo()->getAlias(), $route), true, '/');
        $method = self::resolveRouteMethod($path, $method);
        $routeKey = $method . ':' . $routePath;
        return $this->storeRoute($routeKey, $path, [
            'module' => $module,
            'path' => $path,
            'route' => $route,
            'route_path' => $routePath,
            'type' => 'lazy',
            'method' => $method,
        ]);
    }

    /**
     * Set up a CLI script route.
     *
     * @param Module $module
     * @param string $route
     * @param string $path
     */
    public function setScript(Module $module, string $route, string $path): static
    {
        $this->CLIScripts['/' . PathUtil::tidy(PathUtil::append($module->getModuleInfo()->getAlias(), $route), true, '/')] = [
            'module' => $module,
            'path' => $path,
            'route' => $route,
            'type' => 'script',
        ];
        $this->scriptsDirty = true;
        return $this;
    }

    /**
     * Check if a named route exists.
     *
     * @param string $name The route name
     */
    public function hasNamedRoute(string $name): bool
    {
        return isset($this->namedRoutes[$name]);
    }

    /**
     * Get the route data for a named route.
     *
     * @param string $name The route name
     *
     * @return ?array The route data array, or null if not found
     */
    public function getNamedRoute(string $name): ?array
    {
        if (!isset($this->namedRoutes[$name])) {
            return null;
        }
        $key = $this->namedRoutes[$name];
        return $this->routes[$key] ?? null;
    }

    /**
     * Get all registered named routes.
     *
     * @return array<string, string> Route names mapped to route keys
     */
    public function getNamedRoutes(): array
    {
        return $this->namedRoutes;
    }

    /**
     * Generate a URL for a named route with parameter substitution.
     *
     * Route patterns use Razy's custom syntax:
     *   :d  → digit(s)
     *   :a  → alphanumeric/non-slash
     *   :w  → word characters
     *   :[regex] → custom character class
     *
     * Parameters are substituted left-to-right into the route pattern's
     * placeholder positions.
     *
     * @param string $name The route name
     * @param array $params Positional parameters to fill placeholders
     * @param array $query Optional query string parameters
     *
     * @return string The generated URL path
     *
     * @throws InvalidArgumentException If the named route does not exist
     * @throws InvalidArgumentException If not enough parameters are provided
     */
    public function route(string $name, array $params = [], array $query = []): string
    {
        if (!isset($this->namedRoutes[$name])) {
            throw new InvalidArgumentException("Named route '{$name}' is not defined.");
        }

        $routeKey = $this->namedRoutes[$name];
        // Extract the URL path from the route key (strip method prefix like "GET:")
        $routePath = $this->routes[$routeKey]['route_path'] ?? $routeKey;
        $url = self::substituteParams($routePath, $params);

        if (!empty($query)) {
            $url .= '?' . \http_build_query($query);
        }

        return $url;
    }

    /**
     * Return the registered routes.
     *
     * @return array
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * COMPILE-ON-DEPLOY (M2): load the route table captured by the deploy
     * compile (BootCompiler). Rows arrive with their precomputed scalars
     * (compiled regex, redirect flags, tidied paths) and re-link the live
     * Module objects by code; Route entities are rehydrated through their
     * real fluent constructors so dispatch sees byte-identical shapes to a
     * live-registration boot. The named-route table is replayed as-is.
     *
     * @param array $rows dumped rows (getRoutes() shape, 'module' => code)
     * @param array $modules live Module objects keyed by code
     *
     * @return $this
     */
    public function loadCompiled(array $rows, array $modules): static
    {
        foreach ($rows as $key => $row) {
            $code = $row['module'];
            if (!isset($modules[$code])) {
                // Module absent from this boot (disabled etc.) — the whole
                // dist fingerprint would have moved; skipping is belt and
                // braces, never a silent semantic change.
                continue;
            }
            $row['module'] = $modules[$code];

            if (\is_array($row['path']) && isset($row['path']['__route'])) {
                $spec = $row['path']['__route'];
                $route = new Route($spec['closure_path']);

                if ('*' !== $spec['method']) {
                    $route->method($spec['method']);
                }
                if (!empty($spec['name'])) {
                    $route->name($spec['name']);
                }
                if (!empty($spec['ready_gate'])) {
                    $route->ready($spec['ready_gate']);
                }
                if (!empty($spec['csrf_exempt'])) {
                    $route->csrfExempt($spec['csrf_exempt']);
                }
                if (!empty($spec['authz'])) {
                    $route->can($spec['authz']);
                }
                if (!empty($spec['exact'])) {
                    $route->exact();
                }
                foreach ($spec['middleware'] as $mwClass) {
                    $route->middleware(new $mwClass());
                }
                if (\array_key_exists('data', $spec)) {
                    $route->contain($spec['data']);
                }

                $row['path'] = $route;
            }

            $this->routes[$key] = $row;
        }

        $this->routesDirty = true;

        return $this;
    }

    /**
     * COMPILE-ON-DEPLOY (M2): replay the named-route index.
     */
    public function loadCompiledNames(array $named): static
    {
        foreach ($named as $name => $routeKey) {
            $this->registerNamedRoute($name, $routeKey);
        }

        return $this;
    }

    /**
     * COMPILE-ON-DEPLOY (M2): replay module middleware (class names — the
     * compiler refused anything else).
     */
    public function loadCompiledMiddleware(array $stack): static
    {
        foreach ($stack as $code => $classes) {
            foreach ($classes as $class) {
                $this->addModuleMiddleware($code, new $class());
            }
        }

        return $this;
    }

    /**
     * Get the routed information after the route is matched.
     */
    public function getRoutedInfo(): array
    {
        return $this->routedInfo;
    }

    /**
     * Reset the routed info metadata.
     *
     * Must be called at the start of each worker request to prevent stale
     * route data from a previous request leaking into 404 error handlers.
     */
    public function resetRoutedInfo(): void
    {
        $this->routedInfo = [];
    }

    /**
     * Match the registered route and execute the matched path.
     *
     * @param string $urlQuery The URL query to match
     * @param string $siteURL The site base URL
     * @param ModuleRegistry $registry The module registry (for announce)
     *
     * @return bool True if a route was matched and executed
     *
     * @throws Throwable
     */
    public function matchRoute(string $urlQuery, string $siteURL, ModuleRegistry $registry): bool
    {
        // Sort routes only when new routes have been added (dirty flag)
        if (RuntimeMode::isCli()) {
            if ($this->scriptsDirty) {
                StringUtil::sortPathLevel($this->CLIScripts);
                $this->scriptsDirty = false;
            }
            $list = $this->CLIScripts;
        } else {
            if ($this->routesDirty) {
                StringUtil::sortPathLevel($this->routes);
                $this->routesDirty = false;
            }
            $list = $this->routes;
        }

        // Determine the current request method for HTTP method filtering
        $requestMethod = !RuntimeMode::isCli() ? ($_SERVER['REQUEST_METHOD'] ?? 'GET') : 'CLI';

        foreach ($list as $routeKey => $data) {
            if (ModuleStatus::Loaded === $data['module']->getStatus()) {
                // HTTP method filtering: skip if the route is restricted to a different method
                $routeMethod = $data['method'] ?? '*';
                if ($routeMethod !== '*' && $routeMethod !== $requestMethod) {
                    continue;
                }

                // Use stored route_path for URL matching (key may contain method prefix)
                $route = $data['route_path'] ?? $routeKey;

                if ($data['type'] === 'standard') {
                    // Use pre-compiled regex from registration time (P4 optimization)
                    $compiledRegex = $data['compiled_regex'] ?? self::compileRouteRegex($route);

                    if (!\preg_match($compiledRegex, $urlQuery, $matches)) {
                        continue;
                    }
                    // Extract the matched route, remaining URL query, and captured arguments
                    \array_shift($matches);
                    $route = \array_shift($matches);
                    $remainingQuery = \array_pop($matches);
                    $args = $matches;
                    $args += \explode('/', \trim($remainingQuery, '/'));
                } else {
                    if (!\str_starts_with($urlQuery, $route)) {
                        continue;
                    }
                    $remainingQuery = \rtrim(\substr($urlQuery, \strlen($route)), '/');
                    $args = \explode('/', $remainingQuery);
                }
                if (($data['exact'] ?? false) && \trim($remainingQuery, '/') !== '') {
                    continue; // RZ-56: an exact route takes no tail
                }

                // Pre-computed tidied path and redirect flag (standard string routes): no per-request tidy/preg_match.
                if (isset($data['tidied_path'])) {
                    $path = $data['tidied_path'];
                } else {
                    $path = (\is_string($data['path'])) ? $data['path'] : $data['path']->getClosurePath();
                    $path = PathUtil::tidy($path, false, '/');
                }

                // Handle redirect routes: use pre-computed flag for standard routes
                $isRedirect = $data['is_redirect'] ?? false;
                if (!$isRedirect && !isset($data['tidied_path'])) {
                    // Lazy/shadow routes: fallback to runtime check
                    $isRedirect = (bool) \preg_match('/^r(@?):(.+)/', $path, $matches);
                    if ($isRedirect) {
                        $data['redirect_absolute'] = ($matches[1] === '@');
                        $data['redirect_target'] = $matches[2];
                    }
                }
                if ($isRedirect) {
                    $redirectPath = $data['redirect_target'];
                    $redirectUrl = PathUtil::append($data['redirect_absolute'] ? $siteURL : $data['module']->getModuleURL(), $redirectPath);
                    Headers::send('Location: ' . $redirectUrl);
                    throw new RedirectException($redirectUrl, 302);
                }

                // Readiness gate (MODULE-LIFECYCLE.md L3): the answer the ERP
                // paid 15 handler-whitelist copies for, now enforced HERE,
                // not by handler discipline. Not-ready never means 404-silence
                // and never means a handler writing into tables that do not
                // exist yet — it means 503 (deploy door) or a 302 into the
                // wizard (declared 'wizard' provision, token-gated at L4).
                $this->evaluateReadinessGate($data['ready_gate'] ?? null, $data['module'], $registry, $siteURL);

                // Determine the executor: shadow routes delegate to the target module
                $executor = (isset($data['target'])) ? $data['target'] : $data['module'];
                if (!$path || !($closure = $executor->getClosure($path))) {
                    return false;
                }

                if ($executor->getStatus() === ModuleStatus::Loaded) {
                    // Build the routed info metadata for the matched route
                    $this->routedInfo = [
                        'url_query' => $urlQuery,
                        'base_url' => PathUtil::append($siteURL, \rtrim($route, '/')),
                        'route' => $data['tidied_route'] ?? PathUtil::tidy('/' . $data['route'], false, '/'),
                        'module' => $data['module_code'] ?? $data['module']->getModuleInfo()->getCode(),
                        'closure_path' => $path,
                        'arguments' => $args,
                        'type' => $data['type'],
                        'method' => $data['method'] ?? '*',
                        'is_shadow' => isset($data['target']),
                    ];

                    if (!\is_string($data['path'])) {
                        $this->routedInfo['contains'] = $data['path']->getData();
                    }

                    // CSRF-RAIL L2: an exemption travels as ROUTED CONTEXT —
                    // the armed door's wrapper middleware reads THIS, never a
                    // Route object (the engine stays object-free), and the
                    // reason requirement lives on the Route entity, so a
                    // context flag can never exist without one.
                    if (($data['path'] ?? null) instanceof Route && $data['path']->isCsrfExempt()) {
                        $this->routedInfo['csrf_exempt'] = (string) $data['path']->getCsrfExemptReason();
                    }

                    // AUTHZ-RAIL: same travel shape as csrf_exempt — the
                    // gate middleware reads the NAME the route declared,
                    // never a Route object; the predicate behind the name
                    // lives in the owning module (RZ-017 boundary holds).
                    if (($data['path'] ?? null) instanceof Route && $data['path']->hasAuthzAbility()) {
                        $this->routedInfo['authz'] = (string) $data['path']->getAuthzAbility();
                    }

                    $registry->announce($data['module']);

                    if ($data['type'] !== 'script') {
                        $data['module']->entry($this->routedInfo);
                    }

                    // Check if any middleware exists before allocating a pipeline object.
                    // In the common case (no middleware), this skips the MiddlewarePipeline
                    // allocation, 3× pipeMany() calls, and isEmpty() check entirely.
                    $moduleCode = $data['module_code'] ?? $data['module']->getModuleInfo()->getCode();
                    $hasRouteMiddleware = !\is_string($data['path']) && $data['path'] instanceof Route && $data['path']->hasMiddleware();
                    $hasModuleMiddleware = isset($this->moduleMiddleware[$moduleCode]) && !empty($this->moduleMiddleware[$moduleCode]);
                    $hasAnyMiddleware = !empty($this->globalMiddleware) || $hasModuleMiddleware || $hasRouteMiddleware;

                    if ($hasAnyMiddleware) {
                        // Build middleware pipeline: global → module → route-level
                        $pipeline = new MiddlewarePipeline();
                        $pipeline->pipeMany($this->globalMiddleware);

                        if ($hasModuleMiddleware) {
                            $pipeline->pipeMany($this->moduleMiddleware[$moduleCode]);
                        }

                        if ($hasRouteMiddleware) {
                            $pipeline->pipeMany($data['path']->getMiddleware());
                        }

                        $finalClosure = $closure;
                        $finalArgs = $args;
                        $pipeline->process($this->routedInfo, static function (array $context) use ($finalClosure, $finalArgs): mixed {
                            $finalClosure(...$finalArgs);
                            return null;
                        });
                    } else {
                        // Fast path: no middleware — direct spread call (faster than call_user_func_array)
                        $closure(...$args);
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Register global middleware that applies to all routes.
     *
     * Global middleware runs before module-level and route-level middleware.
     *
     * @param MiddlewareInterface|Closure ...$middleware One or more middleware
     *
     * @return $this Fluent interface
     */
    public function addGlobalMiddleware(MiddlewareInterface|Closure ...$middleware): static
    {
        foreach ($middleware as $mw) {
            $this->globalMiddleware[] = $mw;
        }
        return $this;
    }

    /**
     * Register module-level middleware that applies to all routes of a specific module.
     *
     * Module middleware runs after global middleware but before route-level middleware.
     *
     * @param string $moduleCode The module code (e.g., 'vendor/module')
     * @param MiddlewareInterface|Closure ...$middleware One or more middleware
     *
     * @return $this Fluent interface
     */
    public function addModuleMiddleware(string $moduleCode, MiddlewareInterface|Closure ...$middleware): static
    {
        $this->moduleMiddleware[$moduleCode] = [...$this->moduleMiddleware[$moduleCode] ?? [], ...\array_values($middleware)];
        return $this;
    }

    /** @return array<MiddlewareInterface|Closure> All global middleware */
    public function getGlobalMiddleware(): array
    {
        return $this->globalMiddleware;
    }

    /** @return array<MiddlewareInterface|Closure> The module's middleware, in running order */
    public function getModuleMiddleware(string $moduleCode): array
    {
        return $this->moduleMiddleware[$moduleCode] ?? [];
    }

    /** Called before the __onLoad stage: later registrations run live on every boot. */
    public function closeInitStage(): void
    {
        $this->initMiddleware = $this->moduleMiddleware;
    }

    /** @return array<MiddlewareInterface|Closure> The module's middleware registered before the __onLoad stage */
    public function getInitMiddleware(string $moduleCode): array
    {
        return ($this->initMiddleware ?? $this->moduleMiddleware)[$moduleCode] ?? [];
    }

    /**
     * Enforce a route's readiness gate (dossier MODULE-LIFECYCLE.md L3).
     * Returns quietly when the gate passes; throws the framework's answer
     * when it does not. Public for testability — production enters through
     * matchRoute(), which calls this at the single, pre-execution door.
     *
     * @throws RedirectException when the gated module declares 'wizard' provision
     * @throws HttpException 503 response already delivered
     *
     * @internal
     */
    public function evaluateReadinessGate(?string $readyGate, Module $owner, ModuleRegistry $registry, string $siteURL): void
    {
        if ($readyGate === null || $readyGate === '') {
            return; // ungated route — the overwhelming majority, zero cost
        }

        $gateCode = $readyGate === 'self' ? $owner->getModuleInfo()->getCode() : $readyGate;

        if ($this->readinessProbe === null) {
            // A gate without a probe is a wiring bug, not a verdict.
            \trigger_error(
                'Razy: a route declares ready => \'' . $readyGate . '\' but no readiness probe is installed.',
                E_USER_WARNING,
            );
            $gateReady = false;
        } else {
            $gateReady = ($this->readinessProbe)($gateCode);
        }

        if (!$gateReady) {
            $this->respondNotReady($gateCode, $registry, $siteURL);
        }
    }

    /**
     * Store a standard or lazy route row with the Route entity's flags (readiness
     * gate, RZ-56 `exact`) and register its name.
     */
    private function storeRoute(string $routeKey, mixed $path, array $row): static
    {
        $this->routes[$routeKey] = $row + [
            'ready_gate' => $path instanceof Route && $path->hasReadyGate() ? $path->getReadyGate() : null,
            'exact' => $path instanceof Route && $path->isExact(),
        ];
        $this->routesDirty = true;
        if ($path instanceof Route && $path->hasName()) {
            $this->registerNamedRoute($path->getName(), $routeKey);
        }

        return $this;
    }

    /**
     * Register a named route mapping.
     *
     * @param string $name The route name
     * @param string $routeKey The route key in the $routes array
     *
     * @throws RuntimeException If a route with the same name is already registered
     */
    private function registerNamedRoute(string $name, string $routeKey): void
    {
        if (isset($this->namedRoutes[$name]) && $this->namedRoutes[$name] !== $routeKey) {
            throw new RuntimeException(
                "Duplicate named route '{$name}'. Already registered to '{$this->namedRoutes[$name]}', cannot re-register to '{$routeKey}'.",
            );
        }
        $this->namedRoutes[$name] = $routeKey;
    }

    /**
     * Answer a not-ready gate (dossier MODULE-LIFECYCLE.md L3). The named
     * module ships the answer style itself through its declared provision:
     * 'wizard' gets a 302 into the framework wizard runner (token-gated at
     * L4 — the runner refuses un-tokened POSTs); anything else gets a 503
     * naming the module and the exact deploy command, JSON-shaped for XHR.
     * Response headers are sent HERE for BOTH answers — main.php's
     * HttpException catch means "already sent, end gracefully", so any
     * thrower that skips the send produces a silent 200-empty (live web
     * dogfood found exactly that on the wizard branch).
     *
     * @throws RedirectException 302 for declared-wizard modules
     * @throws HttpException 503 response already delivered
     */
    private function respondNotReady(string $gateCode, ModuleRegistry $registry, string $siteURL): never
    {
        $target = $registry->get($gateCode);

        if ($target !== null && $target->getModuleInfo()->getProvision() === 'wizard') {
            $url = PathUtil::append($siteURL, '__setup/' . \rawurlencode($gateCode));

            // Same contract as the 503 branch and the redirect-route precedent
            // (:512): the THROWER sends the response — main.php's HttpException
            // catch means "already sent, end gracefully", so throwing bare here
            // produced a silent 200-empty. Live web dogfood found this.
            Headers::send('HTTP/1.1 302', true, 302);
            Headers::send('Location: ' . $url, true);

            throw new RedirectException($url, 302);
        }

        $fix = 'php Razy.phar migrate <dist>  (inspect first: php Razy.phar migrate <dist> --status)';
        $wantsJson = \strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || \str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

        Headers::send('HTTP/1.1 503', true, 503);
        Headers::send('Retry-After: 60');

        if ($wantsJson) {
            Headers::send('Content-Type: application/json; charset=utf-8');
            echo \json_encode([
                'error' => 'module-not-ready',
                'module' => $gateCode,
                'message' => "Module '{$gateCode}' is not ready: its declared migrations have not been applied.",
                'fix' => $fix,
            ], JSON_UNESCAPED_SLASHES);
        } else {
            Headers::send('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>503 — module not ready</title></head>'
                . '<body style="font-family:system-ui,sans-serif;max-width:38rem;margin:4rem auto;padding:0 1rem">'
                . '<h1>503 — module not ready</h1>'
                . '<p>Module <code>' . \htmlspecialchars($gateCode, ENT_QUOTES, 'UTF-8')
                . '</code> is installed but its declared migrations have not been applied yet.</p>'
                . '<p>Deploy its schema, then retry:</p><pre>' . \htmlspecialchars($fix, ENT_QUOTES, 'UTF-8') . '</pre>'
                . '<p><small>This answer is derived from the migration ledger at request time — '
                . 'apply the migrations and the very next request passes.</small></p>'
                . '</body></html>';
        }

        throw new HttpException(503, "Route refused: module '{$gateCode}' is not ready.");
    }
}
