<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Core module lifecycle manager responsible for loading, initializing,
 * and orchestrating module controllers including routing, API commands,
 * bridge commands, event listeners, and inter-module communication.
 *
 *
 * @license MIT
 */

namespace Razy;

use Closure;
use Razy\Bridge\HttpEndpoint;
use Razy\Contract\ContainerInterface;
use Razy\Contract\DistributorInterface;
use Razy\Contract\MiddlewareInterface;
use Razy\Contract\ModuleInterface;
use Razy\Distributor\RouteDispatcher;
use Razy\Exception\ModuleConfigException;
use Razy\Exception\ModuleLoadException;
use Razy\Module\ClosureLoader;
use Razy\Module\CommandRegistry;
use Razy\Module\EventDispatcher;
use Razy\Module\ModuleStatus;
use Razy\Util\PathUtil;
use ReflectionClass;
use Throwable;

/**
 * Represents a single loaded module within a Distributor context.
 *
 * Manages the full module lifecycle: loading the controller, initialization,
 * prerequisite validation, API/bridge command registration, event dispatching,
 * route registration, and inter-module communication. Each Module instance
 * wraps a Controller and its associated ModuleInfo metadata.
 *
 * @class Module
 */
class Module implements ModuleInterface
{
    /** @var bool Whether this module can handle route requests */
    private bool $routable = true;

    /** @var ClosureLoader Manages closure file loading and binding */
    private ClosureLoader $closureLoader;

    /** @var CommandRegistry Manages API and bridge command registration */
    private CommandRegistry $commands;

    /** @var EventDispatcher Manages event listener registration and dispatching */
    private EventDispatcher $eventDispatcher;

    /** @var Controller|null The module's controller instance */
    private ?Controller $controller = null;

    /** @var ModuleInfo Module metadata and configuration */
    private ModuleInfo $moduleInfo;

    /** @var Agent The agent proxy for this module */
    private Agent $agent;

    /** @var ThreadManager Thread manager for background tasks */
    private ThreadManager $threadManager;

    /** @var ModuleStatus Current lifecycle status of the module */
    private ModuleStatus $status = ModuleStatus::Pending;

    /** @var array<string, true> Agent calls made in __onInit that a compiled boot cannot replay: `compile` refuses each */
    private array $initOnlyCalls = [];

    /** @var bool Whether the module has completed its first initialization */
    private bool $initialized = false;

    /** @var Container|null Module-level child container (delegates to Application container) */
    private ?Container $container = null;

    /**
     * Module constructor.
     *
     * @param Distributor|Standalone $distributor The runtime (a dist, or the standalone app)
     * @param string $path The folder path of the Distributor
     * @param array $moduleConfig
     * @param string $version The specified version to load, leave blank to load default or dev
     * @param bool $sharedModule
     * @param bool $standalone When true, uses ultra-flat standalone layout (no version subdir, no package.php)
     *
     * @throws ModuleConfigException
     */
    public function __construct(private readonly DistributorInterface $distributor, string $path, array $moduleConfig, string $version = 'default', bool $sharedModule = false, bool $standalone = false)
    {
        $this->moduleInfo = new ModuleInfo($path, $moduleConfig, $version, $sharedModule, null, $standalone);

        // Register this module's API name with the distributor if one is defined
        if (\strlen($this->moduleInfo->getAPIName()) > 0) {
            $this->distributor->getRegistry()->registerAPI($this);
        }

        // Register each prerequisite package with the distributor for conflict tracking
        $moduleCode = $this->moduleInfo->getCode();
        foreach ($this->moduleInfo->getPrerequisite() as $package => $pVersion) {
            $this->distributor->getPrerequisites()->prerequisite($package, $pVersion, $moduleCode);
        }

        // Create module-level child container (parent = Application container)
        $this->initializeContainer();

        // Create sub-objects via factory method (shared with resetForWorker)
        $this->agent = $this->createAgent();
        $this->threadManager = $this->createThreadManager();

        // Initialize sub-objects for delegated responsibilities
        $this->closureLoader = new ClosureLoader($this->moduleInfo, $this->distributor->isStrict(), $this->distributor->getCode());
        $this->commands = new CommandRegistry();
        $this->eventDispatcher = new EventDispatcher();
    }

    /**
     * Start to initial the module.
     * If the controller is missing or the module cannot
     * initialize (__onInit event), the module will not add into the loaded module list.
     *
     * @throws Throwable
     */
    public function initialize(): bool
    {
        // In worker mode (Caddy/FrankenPHP), reset module state between requests
        if (\defined('WORKER_MODE') && WORKER_MODE && $this->initialized && $this->controller) {
            $this->resetForWorker();
            // Re-run initialization with a fresh agent
            $this->status = ModuleStatus::Initialing;
            $this->status = (!$this->controller->__onInit($this->agent)) ? ModuleStatus::Failed : ModuleStatus::InQueue;
            return true;
        }

        // Verify that all prerequisite packages are installed at compatible versions
        $moduleCode = $this->moduleInfo->getCode();
        foreach ($this->moduleInfo->getPrerequisite() as $package => $pVersion) {
            $satisfies = $this->distributor->getPrerequisites()->checkInstalledVersion($package, $pVersion);
            if (false === $satisfies) {
                // Installed version doesn't satisfy this module's constraint
                throw new ModuleLoadException(
                    "Module '{$moduleCode}' failed to load: prerequisite version conflict.\n" .
                    "Package '{$package}' requires '{$pVersion}', but installed version is incompatible.\n" .
                    "Run 'php Razy.phar compose {$this->distributor->getCode()}' to resolve dependencies.",
                );
            }
        }

        // If the Controller entity does not initialize
        if (null === $this->controller) {
            $this->buildController();

            // Run initialization: __onInit returns false on failure
            $this->status = ModuleStatus::Initialing;
            $this->status = (!$this->controller->__onInit($this->agent)) ? ModuleStatus::Failed : ModuleStatus::InQueue;
            $this->initialized = true;

            return true;
        }

        return true;
    }

    /**
     * COMPILE-ON-DEPLOY (M2): capture every declaration table __onInit has
     * produced. String-path declarations are data and travel; Closure
     * registrations cannot be serialized and are reported in _refusals so
     * the compiler can REFUSE compilation loudly (never replay a partial
     * semantic silently).
     */
    public function dumpDeclarations(): array
    {
        $refusals = [];
        $events = [];
        $observers = [];

        // Storage shape (Module\EventDispatcher): events[moduleCode][eventName] => path.
        // The dump keys the FULL 'vendor/module:event' so replay feeds listen()
        // exactly what the live path fed it — the event name must survive.
        $regs = $this->eventDispatcher->getRegistrations();
        foreach ($regs['events'] as $moduleCode => $byName) {
            foreach ($byName as $eventName => $p) {
                if ($p instanceof Closure) {
                    $refusals[] = "closure listener on '{$moduleCode}:{$eventName}'";

                    continue;
                }
                $events[$moduleCode . ':' . $eventName] = $p;
            }
        }
        foreach ($regs['observers'] as $moduleCode => $byName) {
            foreach ($byName as $eventName => $p) {
                if ($p instanceof Closure) {
                    $refusals[] = "closure observer on '{$moduleCode}:{$eventName}'";

                    continue;
                }
                $observers[$moduleCode . ':' . $eventName] = $p;
            }
        }

        foreach (\array_keys($this->initOnlyCalls) as $call) {
            $refusals[] = $call . '() in __onInit (a compiled boot does not re-run it; register it in __onLoad)';
        }

        return [
            'api' => $this->getAPICommands(),
            'bridge' => $this->getBridgeCommands(),
            'bindings' => $this->closureLoader->getBindings(),
            'events' => $events,
            'observers' => $observers,
            '_refusals' => $refusals,
        ];
    }

    /**
     * COMPILE-ON-DEPLOY (M2): replay a recorded declaration table (see
     * dumpDeclarations) — the controller is built (opcache-hot include, no
     * __onInit), every table re-registered through its real door so side
     * tables (registry listener index etc.) stay consistent by
     * construction.
     */
    public function applyDeclarations(array $decl): void
    {
        $this->buildController();

        foreach ($decl['api'] ?? [] as $command => $path) {
            $this->addAPICommand($command, $path);
        }
        foreach ($decl['bridge'] ?? [] as $command => $path) {
            $this->addBridgeCommand($command, $path);
        }
        foreach ($decl['bindings'] ?? [] as $method => $path) {
            $this->closureLoader->bind($method, $path);
        }
        foreach ($decl['events'] ?? [] as $event => $p) {
            $this->listen($event, $p);
        }
        foreach ($decl['observers'] ?? [] as $event => $p) {
            $this->observe($event, $p);
        }

        $this->status = ModuleStatus::InQueue;
        $this->initialized = true;
    }

    /**
     * Raw listener/observer registration tables (closure values included).
     * The door for READ-ONLY consumers (SkillsGenerator's module skills):
     * who listens to what, closures counted too. Compile replay uses
     * dumpDeclarations() instead — closures are refusal material THERE,
     * documentation material HERE.
     */
    public function getEventRegistrations(): array
    {
        return $this->eventDispatcher->getRegistrations();
    }

    /**
     * Check if a module is loaded and available in the current distributor.
     *
     * Use this to conditionally integrate with optional modules:
     *   if ($this->module->hasModule('es_analytics')) { ... }
     *
     * @param string $moduleCode The module code to check
     *
     * @return bool True if the module is in the loaded queue
     */
    public function hasModule(string $moduleCode): bool
    {
        return $this->distributor->getRegistry()->isInQueue($moduleCode);
    }

    /**
     * Whether a module is READY — declared migrations all applied, derived
     * from the migration ledger at call time (MODULE-LIFECYCLE.md L1/L3).
     * Distinct from hasModule(): loaded is memory, ready is schema. Route
     * gating belongs on the registration door (`Route::ready(...)`,
     * `Agent::readyRoutes()`), not in handler bodies — this answers internal
     * logic branches, not request admission.
     *
     * @param string $moduleCode The module code to check
     *
     * @throws Exception\DatabaseException When the ledger is unreachable (fail-loud by design)
     */
    public function moduleReady(string $moduleCode): bool
    {
        return $this->distributor->moduleReady($moduleCode);
    }

    /**
     * Put the callable into the list to wait for executing until other specified modules has ready.
     *
     * @param string $moduleCode
     * @param callable $caller
     *
     * @return $this
     */
    public function await(string $moduleCode, callable $caller): self
    {
        $caller = $caller(...)->bindTo($this->controller);
        $this->distributor->getRegistry()->addAwait($moduleCode, $caller);

        return $this;
    }

    /**
     * Execute API command.
     *
     * @param ModuleInfo $module The request module
     * @param string $command The API command
     * @param array $args The arguments will pass to API command
     *
     * @return mixed
     *
     * @throws Throwable
     */
    public function execute(ModuleInfo $module, string $command, array $args): mixed
    {
        return $this->commands->execute($module, $command, $args, $this->controller, $this->closureLoader);
    }

    /**
     * Execute an API command internally without ModuleInfo validation (internal HTTP bridge).
     *
     * @deprecated since RZ-53: null means unknown, failed or a real null alike; use executeInternalChecked(). Behaviour unchanged.
     */
    public function executeInternalCommand(string $command, array $args): mixed
    {
        return $this->commands->executeInternalCommand($command, $args, $this->controller, $this->closureLoader);
    }

    /**
     * Execute an API command and say what happened: `['status' => 'ok|denied|unknown|failed', 'value' => ..., 'error' => ?Throwable]`.
     *
     * @return array{status: 'ok'|'denied'|'unknown'|'failed', value: mixed, error: ?Throwable}
     */
    public function executeChecked(ModuleInfo $module, string $command, array $args): array
    {
        return $this->commands->executeChecked($module, $command, $args, $this->controller, $this->closureLoader);
    }

    /**
     * Same as executeChecked() without the __onAPICall gate (operator-trust path: CLI, embedding, stdio servers).
     *
     * @return array{status: 'ok'|'denied'|'unknown'|'failed', value: mixed, error: ?Throwable}
     */
    public function executeInternalChecked(string $command, array $args): array
    {
        return $this->commands->executeInternalChecked($command, $args, $this->controller, $this->closureLoader);
    }

    /**
     * Touch to inform it has handshake from another module.
     *
     * @param ModuleInfo $module
     * @param string $version
     * @param string $message
     */
    public function touch(ModuleInfo $module, string $version, string $message): bool
    {
        return$this->controller->__onTouch($module, $version, $message);
    }

    /**
     * Send a handshake to specified module to acknowledge it can access API.
     *
     * @param string $moduleCode
     * @param string $message
     */
    public function handshake(string $moduleCode, string $message = ''): bool
    {
        return $this->distributor->getRegistry()->handshakeTo($moduleCode, $this->moduleInfo, $this->moduleInfo->getVersion(), $message);
    }

    /**
     * Update module status to processing that it is already in require list.
     *
     * @return $this
     */
    public function standby(): self
    {
        if (ModuleStatus::Pending === $this->status) {
            $this->status = ModuleStatus::Processing;
        }

        return $this;
    }

    /**
     * Reload the module from disk during worker mode without process restart.
     *
     * This method supports the "Rebind" strategy (Strategy C+) for worker
     * lifecycle management. It re-includes the controller file (which uses
     * anonymous classes), reloads package.php config, rebinds container
     * services, and re-runs initialization.
     *
     * Because Razy controllers use anonymous classes (`return new class extends Controller`),
     * each re-include produces a new unique class definition that does not
     * conflict with the previously loaded one. The old controller instance
     * and its anonymous class definition will be garbage-collected when all
     * references are released (though the class entry persists in PHP's
     * class table until process termination).
     *
     * @return bool True if reload succeeded
     */
    public function reloadFromDisk(): bool
    {
        if ($this->controller === null) {
            return false;
        }

        try {
            // 1. Build controller path and re-include
            $controllerPath = PathUtil::append(
                $this->moduleInfo->getPath(),
                'controller',
                $this->moduleInfo->getClassName() . '.php',
            );

            if (!\is_file($controllerPath)) {
                return false;
            }

            $newController = include $controllerPath;
            $reflected = new ReflectionClass($newController);

            if (!$reflected->isAnonymous()) {
                // Named class detected — cannot rebind, needs restart
                return false;
            }

            // 2. Instantiate the new controller
            $newControllerInstance = $reflected->newInstance($this);

            if (!$newControllerInstance instanceof Controller) {
                return false;
            }

            // 3. Replace controller reference (old one will be GC'd)
            $this->controller = $newControllerInstance;

            // 4. Reset subsystems (same as resetForWorker)
            $this->routable = true;
            $this->closureLoader->reset();
            $this->eventDispatcher->reset();
            $this->distributor->getRegistry()->unregisterModuleListeners($this);
            $this->agent = $this->createAgent();
            $this->threadManager = $this->createThreadManager();

            // 5. Reload container bindings from refreshed package.php
            $this->reloadContainerBindings();

            // 6. Re-initialize the controller
            $this->status = ModuleStatus::Initialing;
            $this->status = (!$this->controller->__onInit($this->agent))
                ? ModuleStatus::Failed
                : ModuleStatus::InQueue;

            return $this->status !== ModuleStatus::Failed;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Get the module thread manager.
     */
    public function getThreadManager(): ThreadManager
    {
        return $this->threadManager;
    }

    /**
     * Unload the module.
     *
     * @return $this
     */
    public function unload(): self
    {
        if (ModuleStatus::Failed !== $this->status) {
            $this->status = ModuleStatus::Unloaded;
        }

        return $this;
    }

    /**
     * Mark the module Disabled before any controller work (dossier
     * MODULE-LIFECYCLE.md L1): the dist enable-list (`config/<dist>/modules.php`)
     * says this module must not run this boot. The module stays visible in the
     * registry as Disabled — absent would lie to `require` diagnostics and to
     * `moduleReady()` (which answers false precisely because Disabled is not
     * ready). Never drops or touches data; uninstall is out of scope (Q6).
     *
     * @return $this
     */
    public function disable(): self
    {
        $this->status = ModuleStatus::Disabled;

        return $this;
    }

    /**
     * Trigger __onReady event when all modules have loaded.
     */
    public function notify(): void
    {
        $this->controller->__onReady();
    }

    /**
     * Get the module status.
     *
     * @return ModuleStatus
     */
    public function getStatus(): ModuleStatus
    {
        return $this->status;
    }

    /**
     * Get the ModuleInfo, includes all standalone module's settings and function.
     *
     * @return ModuleInfo
     */
    public function getModuleInfo(): ModuleInfo
    {
        return $this->moduleInfo;
    }

    /**
     * Get the module's controller instance.
     *
     * FRAMEWORK-INTERNAL (the MCP provider reflects bridge handler
     * signatures through it) — not an api() Emitter probe and not a
     * module-code surface; RZ-017's trap does not apply here, same
     * standing as the CSRF door's module-resolver access.
     */
    public function getController(): ?Controller
    {
        return $this->controller;
    }

    /**
     * Get the module's closure loader.
     *
     * FRAMEWORK-INTERNAL for the same reason as getController(): handler
     * introspection (MCP tool schemas) must resolve handlers exactly the
     * way execution will, through this same loader and its cache.
     */
    public function getClosureLoader(): ClosureLoader
    {
        return $this->closureLoader;
    }

    /**
     * Get the module's data folder of the application.
     *
     * @param string $module
     * @param bool $isURL
     */
    public function getDataPath(string $module = '', bool $isURL = false): string
    {
        return $this->distributor->getDataPath($module ?: $this->moduleInfo->getCode(), $isURL);
    }

    /**
     * Check if the module is able to route.
     */
    public function isRoutable(): bool
    {
        return $this->routable;
    }

    /**
     * Get the routed information.
     */
    public function getRoutedInfo(): array
    {
        return $this->distributor->getRouter()->getRoutedInfo();
    }

    /**
     * Register the API command.
     *
     * @param string $command The API command will register
     *
     * @return $this
     *
     * @throws Throwable
     */
    public function addAPICommand(string $command, string $path): static
    {
        $this->commands->addAPICommand($command, $path, $this->closureLoader);

        return $this;
    }

    /**
     * Get all registered API commands.
     *
     * @return array<string, string> Array of command => closure path
     */
    public function getAPICommands(): array
    {
        return $this->commands->getAPICommands();
    }

    /**
     * Whether an API command with this name is registered.
     *
     * The probe behind Emitter::has() — the sanctioned replacement for
     * method_exists() on API objects (dossier MODULE-LIFECYCLE.md L0).
     *
     * @param string $command
     */
    public function hasAPICommand(string $command): bool
    {
        return $this->commands->has($command);
    }

    /**
     * Register a bridge command for cross-distributor communication.
     * Bridge commands are separate from API commands - they are exposed to other distributors.
     *
     * @param string $command The bridge command name
     * @param string $path The path to the closure file
     *
     * @return $this
     *
     * @throws Error
     */
    public function addBridgeCommand(string $command, string $path): static
    {
        $this->commands->addBridgeCommand($command, $path);

        return $this;
    }

    /**
     * Get all registered bridge commands.
     *
     * @return array<string, string> Array of command => closure path
     */
    public function getBridgeCommands(): array
    {
        return $this->commands->getBridgeCommands();
    }

    /**
     * Execute a bridge command for cross-distributor calls.
     * Unlike API commands, bridge commands are designed for external distributor access.
     *
     * @param array $meta Signature envelope: ts/nonce/sig (required when RAZY_BRIDGE_SECRET is set)
     *
     * @return mixed The value, or null when unknown, denied or failed (executeBridgeChecked() tells which)
     *
     * @throws Throwable
     */
    public function executeBridgeCommand(string $sourceDistributor, string $command, array $args, array $meta = []): mixed
    {
        if (!BridgeSignature::verifyMeta($sourceDistributor, $this->getModuleInfo()->getCode(), $command, $args, $meta)) {
            return null;
        }

        return $this->commands->executeBridgeCommand($sourceDistributor, $command, $args, $this->controller, $this->closureLoader);
    }

    /**
     * Run a bridge command through the __onBridgeCall gate and say what happened. When RAZY_BRIDGE_SECRET is set,
     * $meta must sign the call (BridgeSignature::verifyMeta(), audit §S3); otherwise it is `denied` and nothing runs.
     *
     * @param bool $containHook Swallow an exception thrown by __onError() (the HTTP bridge answers JSON)
     *
     * @return array{status: 'ok'|'denied'|'unknown'|'failed', value: mixed, error: ?Throwable}
     */
    public function executeBridgeChecked(string $sourceDistributor, string $command, array $args, array $meta = [], bool $containHook = false): array
    {
        if (!BridgeSignature::verifyMeta($sourceDistributor, $this->getModuleInfo()->getCode(), $command, $args, $meta)) {
            return ['status' => CommandRegistry::STATUS_DENIED, 'value' => null, 'error' => null];
        }

        return $this->commands->executeBridgeChecked($sourceDistributor, $command, $args, $this->controller, $this->closureLoader, $containHook);
    }

    /** R1: answer signed bridge calls over HTTP for this dist, at the endpoint's path, without a session (docs/bridge-http.md). */
    public function serveBridgeHttp(HttpEndpoint $endpoint): static
    {
        $this->distributor->getRequestResolver()->addSessionless($endpoint->resolver($this->distributor->getRegistry()), $this->getModuleInfo()->getCode() . '#bridge-http', $endpoint->path());

        return $this;
    }

    /**
     * Register a listener for an event from another module.
     *
     * The listener is always registered, but returns whether the target module
     * is currently loaded. This helps developers know if their listener will fire:
     * - true: Target module is loaded, listener will fire when event is triggered
     * - false: Target module not loaded yet (may load later, or may never load)
     *
     * @param string $event Event name in format 'vendor/module:event_name'
     * @param string|Closure $path Closure or path to closure file
     *
     * @return bool True if target module is loaded, false otherwise
     *
     * @throws Error If event is already registered
     */
    public function listen(string $event, string|Closure $path): bool
    {
        $this->eventDispatcher->listen($event, $path);

        // Register in centralized listener index for O(1) event resolution
        [$moduleCode, $eventName] = \explode(':', $event);
        $this->distributor->getRegistry()->registerListener($moduleCode, $eventName, $this);

        return $this->distributor->getRegistry()->getLoadedModule($moduleCode) !== null;
    }

    /**
     * Register an observer for an emitter event (runs on {@see Controller::trigger()}, before {@see EventEmitter::resolve()}).
     *
     * @param string $event Event name in format 'vendor/module:event_name'
     * @param string|Closure $path Closure or path to closure file
     *
     * @return bool True if the emitter module is loaded
     */
    public function observe(string $event, string|Closure $path): bool
    {
        $this->eventDispatcher->observe($event, $path);

        [$moduleCode, $eventName] = \explode(':', $event);
        $this->distributor->getRegistry()->registerObserver($moduleCode, $eventName, $this);

        return $this->distributor->getRegistry()->getLoadedModule($moduleCode) !== null;
    }

    /**
     * Create an EventEmitter instance to fire an event.
     *
     * Creates an EventEmitter that can be used to trigger listeners.
     * Call resolve() on the returned emitter to dispatch the event.
     *
     * Flow: createEmitter() -> EventEmitter::resolve() -> Module::fireEvent() -> Listeners
     *
     * @param string $event The event name to fire
     * @param callable|null $callback Optional callback executed when resolving
     *
     * @return EventEmitter The emitter instance - call resolve() to dispatch
     *
     * @see Controller::trigger() Preferred method from controllers
     */
    public function createEmitter(string $event, ?callable $callback = null): EventEmitter
    {
        return $this->distributor->getRegistry()->createEmitter($this, $event, !$callback ? null : $callback(...));
    }

    /**
     * Check the event is dispatched.
     *
     * @param string $moduleCode
     * @param string $event The event name
     */
    public function isEventListening(string $moduleCode, string $event): bool
    {
        return $this->eventDispatcher->isEventListening($moduleCode, $event);
    }

    public function isEventObserving(string $moduleCode, string $event): bool
    {
        return $this->eventDispatcher->isEventObserving($moduleCode, $event);
    }

    /**
     * Trigger the event; a listener's throw goes to its controller's __onError().
     *
     * @throws Throwable
     */
    public function fireEvent(string $moduleCode, string $event, array $args): mixed
    {
        return $this->eventDispatcher->fireEvent($moduleCode, $event, $args, $this->controller, $this->closureLoader);
    }

    /** @return array{value: mixed, error: ?Throwable} listener outcome, a throw contained (EventEmitter::isolate()) */
    public function fireEventIsolated(string $moduleCode, string $event, array $args): array
    {
        return $this->eventDispatcher->fireEventIsolated($moduleCode, $event, $args, $this->controller, $this->closureLoader);
    }

    public function fireObserver(string $moduleCode, string $event, array $args): mixed
    {
        return $this->eventDispatcher->fireObserver($moduleCode, $event, $args, $this->controller, $this->closureLoader);
    }

    /**
     * Prepare stage, module will trigger __onLoad event to determine the module is allowed to load or not.
     */
    public function prepare(): bool
    {
        if ($this->controller->__onLoad($this->agent)) {
            $this->status = ModuleStatus::Loaded;
            return true;
        }

        return false;
    }

    /**
     * Add standard route into the route list, regular expression string supported.
     *
     * Supports HTTP method prefix syntax: 'GET /users', 'POST /api/data', 'GET|POST /form'.
     * Routes without a method prefix match any HTTP method.
     *
     * @param string $route The path of the route (optionally prefixed with HTTP method)
     * @param string|Route $path The Route entity or the path of the closure file by the method name
     *
     * @return $this
     */
    public function addRoute(string $route, mixed $path): static
    {
        // Parse HTTP method prefix (e.g., 'GET /users' → method='GET', route='/users')
        [$method, $route] = RouteDispatcher::parseMethodPrefix($route);

        // Standardize the route string
        $route = \rtrim(PathUtil::tidy($route, false, '/'), '/');

        if (!$route) {
            $route = '/';
        }

        // R1 Fix: Auto-prepend leading slash if missing
        if ($route !== '/' && $route[0] !== '/') {
            $route = '/' . $route;
        }

        $this->distributor->getRouter()->setRoute($this, $route, $path, $method);

        return $this;
    }

    /**
     * Add shadow route.
     *
     * @param string $route
     * @param string $moduleCode
     * @param string $path
     *
     * @return $this
     */
    public function addShadowRoute(string $route, string $moduleCode, string $path): self
    {
        $targetModule = $this->distributor->getRegistry()->getLoadedModule($moduleCode);
        $this->distributor->getRouter()->setShadowRoute($this, $route, $targetModule, $path);

        return $this;
    }

    /**
     * Add CLI script path into the script list.
     *
     * @param string $route The path of the route
     * @param string $path The path of the closure file
     *
     * @return $this
     */
    public function addScript(string $route, string $path): self
    {
        $this->distributor->getRouter()->setScript($this, $route, $path);

        return $this;
    }

    /**
     * Trigger __onRouted event when the application has routed into a module.
     */
    public function announce(ModuleInfo $moduleInfo): void
    {
        if (ModuleStatus::Loaded === $this->status) {
            if (RuntimeMode::isCli()) {
                $this->controller->__onScriptReady($moduleInfo);
            } else {
                $this->controller->__onRouted($moduleInfo);
            }
        }
    }

    /**
     * Trigger __onRequire event before ready stage.
     */
    public function validate(): bool
    {
        // Check each required module is loaded and can satisfy its own requirements
        $requires = $this->moduleInfo->getRequire();
        foreach ($requires as $moduleCode => $package) {
            $module = $this->distributor->getRegistry()->getLoadedModule($moduleCode);
            // Fail if the required module isn't loaded, isn't fully loaded, or fails its own require()
            if (!$module || $module->getStatus() !== ModuleStatus::Loaded || !$module->require()) {
                $this->status = ModuleStatus::Loaded;
                return false;
            }
        }
        return true;
    }

    /**
     * Start require the loaded module.
     */
    public function require(): bool
    {
        return $this->controller->__onRequire();
    }

    // ── Package Lifecycle Triggers ────────────────────────────────
    // These methods delegate to the controller only when it uses
    // PackageTrait. If the controller does not use PackageTrait,
    // safe defaults are returned (true/0/void).

    /**
     * Check whether the controller uses PackageTrait.
     */
    public function hasPackageTrait(): bool
    {
        if ($this->controller === null) {
            return false;
        }

        return \in_array(PackageTrait::class, \class_uses($this->controller) ?: [], true);
    }

    /**
     * Trigger __onPackageStart on the controller.
     *
     * Called by PackageRunner before the main execution/serve phase.
     * Returns true (allow) if the controller does not use PackageTrait.
     *
     * @param array{package_name: string, version: string, mode: string, args: string[]} $packageInfo
     *
     * @return bool False to abort package execution
     */
    public function packageStart(array $packageInfo): bool
    {
        if (!$this->hasPackageTrait()) {
            return true;
        }

        return $this->controller->__onPackageStart($packageInfo);
    }

    /**
     * Execute the package's exec-mode entry point.
     *
     * Called by PackageRunner for exec-mode packages.
     * Triggers the __onPackageExec() lifecycle hook on the controller.
     * Returns 0 if the controller does not use PackageTrait.
     *
     * @param array{package_name: string, version: string, mode: string, args: string[]} $packageInfo
     *
     * @return int Exit code (0 = success)
     */
    public function packageExec(array $packageInfo): int
    {
        if (!$this->hasPackageTrait()) {
            return 0;
        }

        return (int) $this->controller->__onPackageExec($packageInfo);
    }

    /**
     * Trigger __onPackageStop on the controller.
     *
     * Called when a package is shutting down (stop signal or exec completed).
     * No-op if the controller does not use PackageTrait.
     */
    public function packageStop(): void
    {
        if ($this->hasPackageTrait()) {
            $this->controller->__onPackageStop();
        }
    }

    /**
     * Trigger __onPackageServe on the controller.
     *
     * Called by PackageRunner for serve-mode packages. This method should
     * BLOCK until the serve is done (e.g., until Ctrl+C / SIGTERM).
     * No-op if the controller does not use PackageTrait.
     *
     * @param array{package_name: string, version: string, mode: string, args: string[]} $packageInfo
     */
    public function packageServe(array $packageInfo): void
    {
        if ($this->hasPackageTrait()) {
            $this->controller->__onPackageServe($packageInfo);
        }
    }

    /**
     * Trigger __onPackageHealthcheck on the controller.
     *
     * Called when the PackageRunner polls this package's health status.
     * Returns false if the controller does not use PackageTrait.
     *
     * @return bool True if healthy
     */
    public function packageHealthcheck(): bool
    {
        if (!$this->hasPackageTrait()) {
            return false;
        }

        return $this->controller->__onPackageHealthcheck();
    }

    /**
     * Get the global template entity.
     *
     * @return Template
     */
    public function getGlobalTemplateEntity(): Template
    {
        return $this->distributor->getGlobalTemplateEntity();
    }

    /**
     * RZ-28: the `.rzx` host of this module's dist (null for a standalone app).
     */
    public function getRzxHost(): ?Rzx\Host
    {
        return $this->distributor instanceof Distributor ? $this->distributor->rzx() : null;
    }

    /**
     * Get the module-level DI container. Falls back to the Distributor chain
     * (Application container) if no module container was created.
     *
     * When a module container exists (the normal case), it has a security
     * blocklist that prevents resolution of internal system classes and
     * blocks parent traversal.
     *
     * @return ContainerInterface|null The Container instance, or null if unavailable
     */
    public function getContainer(): ?ContainerInterface
    {
        // Always prefer the module child container (which has the security blocklist).
        // Only fall back to the raw distributor container when no child was created,
        // which should only happen in edge cases where no Application container exists.
        return $this->container ?? $this->distributor->getContainer();
    }

    /**
     * Get the distributor site root URL.
     */
    public function getSiteURL(): string
    {
        return $this->distributor->getSiteURL();
    }

    /**
     * Get the module relative URL path.
     */
    public function getModuleURL(): string
    {
        return PathUtil::tidy(PathUtil::append($this->distributor->getSiteURL(), $this->moduleInfo->getAlias()), true, '/');
    }

    /**
     * @param array $routedInfo
     *
     * @return $this
     */
    public function entry(array $routedInfo): static
    {
        $this->controller->__onEntry($routedInfo);
        return $this;
    }

    /**
     * Add lazy route into the route list.
     *
     * Supports HTTP method prefix syntax: 'GET /users', 'POST /api/data'.
     * Routes without a method prefix match any HTTP method.
     *
     * @param string $route The path of the route (optionally prefixed with HTTP method)
     * @param string $path The path of the closure file
     *
     * @return $this
     */
    public function addLazyRoute(string $route, string|Route $path): static
    {
        // Parse HTTP method prefix (e.g., 'POST /submit' → method='POST', route='/submit')
        [$method, $route] = RouteDispatcher::parseMethodPrefix($route);

        $this->distributor->getRouter()->setLazyRoute($this, $route, $path, $method);

        return $this;
    }

    /** Define a dist-wide authorization ability (AUTHZ-RAIL) on the distributor's gate. */
    public function addAuthzAbility(string $ability, Closure $check): static
    {
        $this->distributor->getAuthzGate()->define($ability, $check);
        $this->noteInitOnly('addAuthzAbility');

        return $this;
    }

    /**
     * RZ-06: this module's dist identity. Read it here, not from the container:
     * dists sharing an Application rebind Identity::class in the shared container.
     */
    public function getAuthzIdentity(): Authz\Identity
    {
        return $this->distributor->getAuthzIdentity();
    }

    /** RZ-06: register the dist's principal resolver (one owning module). */
    public function setIdentityResolver(Closure $resolver): static
    {
        $this->distributor->getAuthzIdentity()->setResolver($resolver, $this->getModuleInfo()->getCode());
        $this->noteInitOnly('identity');

        return $this;
    }

    /** RZ-12: the current request's context (what the dist's resolvers recorded). */
    public function getRequestContext(): Http\RequestContext
    {
        return $this->distributor->getRequestContext();
    }

    /** RZ-13: add a readiness check to the dist's registry, named `<module code>:<name>`. */
    public function addHealthCheck(string $name, Closure $check, bool $critical = true): static
    {
        $this->distributor->getHealthChecks()->register($this->getModuleInfo()->getCode() . ':' . $name, $check, $critical);
        $this->noteInitOnly('addHealthCheck');

        return $this;
    }

    /** RZ-12: add this module's resolver to the dist's request-resolver stage. */
    public function addRequestResolver(Closure $resolver): static
    {
        $this->distributor->getRequestResolver()->add($resolver, $this->getModuleInfo()->getCode());
        $this->noteInitOnly('resolveRequest');

        return $this;
    }

    /** RZ-56: set the dist's not-found answer (one owning module). */
    public function setNotFoundHandler(Closure $handler): static
    {
        $this->distributor->getNotFoundHandler()->set($handler, $this->getModuleInfo()->getCode());
        $this->noteInitOnly('onNotFound');

        return $this;
    }

    /** RZ-06: replace how the dist renders authz refusals (one owning module). */
    public function setAuthzDenialRenderer(Closure $renderer): static
    {
        $this->distributor->getAuthzDenial()->setRenderer($renderer, $this->getModuleInfo()->getCode());
        $this->noteInitOnly('onAuthzDenied');

        return $this;
    }

    /**
     * Register module-level middleware for all routes of this module.
     *
     * @param MiddlewareInterface|Closure ...$middleware
     *
     * @return $this
     */
    public function addModuleMiddleware(MiddlewareInterface|Closure ...$middleware): static
    {
        $this->distributor->getRouter()->addModuleMiddleware(
            $this->moduleInfo->getCode(),
            ...$middleware,
        );
        return $this;
    }

    /**
     * Bind the specified closure file to a controller method for internal {@code $this} calls.
     *
     * Not exposed via {@code api('module')->method()} — use {@see addAPICommand()} for that.
     *
     * @param string $method
     * @param string $path
     *
     * @return $this
     */
    public function bind(string $method, string $path): self
    {
        $this->closureLoader->bind($method, $path);

        return $this;
    }

    /**
     * Get the module bound closure.
     *
     * @param string $method
     */
    public function getBinding(string $method): string
    {
        return $this->closureLoader->getBinding($method);
    }

    /**
     * Load the closure under the module controller folder.
     *
     * @param string $path
     *
     * @return Closure|null
     *
     * @throws Error
     */
    public function getClosure(string $path): ?Closure
    {
        return $this->closureLoader->getClosure($path, $this->controller);
    }

    /**
     * Get the module's API Emitter.
     *
     * @param string $moduleCode
     *
     * @return Emitter|null
     */
    public function getEmitter(string $moduleCode): ?Emitter
    {
        return $this->distributor->getRegistry()->createAPI($this)->request($moduleCode);
    }

    /**
     * Load the module configuration file.
     *
     * @throws Error
     */
    public function loadConfig(): Configuration
    {
        $path = PathUtil::append(SYSTEM_ROOT, 'config', $this->distributor->getCode(), $this->moduleInfo->getClassName() . '.php');
        return new Configuration($path);
    }

    /**
     * Trigger onDispose event.
     *
     * @return $this
     */
    public function dispose(): static
    {
        $this->controller->__onDispose();
        return $this;
    }

    /** A closure registration no artifact carries: made in __onInit, a compiled boot would lack it, so dumpDeclarations() refuses it. */
    private function noteInitOnly(string $agentCall): void
    {
        if ($this->status === ModuleStatus::Initialing) {
            $this->initOnlyCalls[$agentCall] = true;
        }
    }

    /**
     * COMPILE-ON-DEPLOY (M2): include + instantiate the module's controller
     * WITHOUT running `__onInit` — the compiled replay supplies __onInit's
     * recorded output via applyDeclarations() instead. RZ-009 is the
     * contract that makes this equivalent: __onInit registers, it does not
     * act; live state belongs to __onLoad/__onRequire, which still run.
     *
     * Body is the exact block initialize() used inline — same file, same
     * error texts, zero drift.
     */
    private function buildController(): void
    {
        // Build the expected controller file path from module metadata
        $controllerPath = PathUtil::append($this->moduleInfo->getPath(), 'controller', $this->moduleInfo->getClassName() . '.php');

        if (\is_file($controllerPath)) {
            // Include the controller file, which should return an anonymous class
            $controller = include $controllerPath;

            $reflected = new ReflectionClass($controller);

            if ($reflected->isAnonymous()) {
                // Instantiate the anonymous controller class, passing this Module
                $this->controller = $reflected->newInstance($this);

                // Validate the controller extends the abstract Controller class
                if (!$this->controller instanceof Controller) {
                    throw new ModuleLoadException(
                        "Controller for module '{$this->moduleInfo->getCode()}' must extend Razy\\Controller, got '" . $reflected->getName() . "'.\n" .
                        "File: {$controllerPath}",
                    );
                }

                return;
            }

            throw new ModuleLoadException(
                "Controller at '{$controllerPath}' for module '{$this->moduleInfo->getCode()}' must return an anonymous class extending Controller.\n" .
                'Got: ' . \get_class($controller),
            );
        }

        // D2 Fix: Improved error message with expected file path and naming convention
        throw new ModuleLoadException(
            "Main controller file not found for module '{$this->moduleInfo->getCode()}'.\n" .
            "Expected file: {$controllerPath}\n" .
            "The controller filename must match the module class name: {$this->moduleInfo->getClassName()}.php\n" .
            'Ensure the file exists and follows the naming convention.',
        );
    }

    /**
     * Reset module state for Caddy/FrankenPHP worker mode
     * Called between requests to clear request-specific state.
     */
    private function resetForWorker(): void
    {
        // Reset routing state
        $this->routable = true;

        // Clear closures, bindings, and events (they will be re-registered in __onInit)
        $this->closureLoader->reset();
        $this->eventDispatcher->reset();

        // Remove this module's listener registrations from centralized index
        $this->distributor->getRegistry()->unregisterModuleListeners($this);

        // Reset agent and thread manager via factory methods
        $this->agent = $this->createAgent();
        $this->threadManager = $this->createThreadManager();

        // Clear scoped singleton instances in the module container
        $this->container?->forgetScopedInstances();

        // Controller persists but its state should be reset
        // The controller's __onInit will handle its own reset
    }

    /**
     * Reload container service bindings from package.php.
     *
     * Removes old service bindings, re-reads package.php via
     * ModuleInfo::reloadConfig(), and registers the new bindings
     * using Container::rebind() for atomic replacement with
     * change notification.
     */
    private function reloadContainerBindings(): void
    {
        if ($this->container === null) {
            return;
        }

        // Track old service keys for cleanup
        $oldServices = $this->moduleInfo->getServices();

        // Reload package.php to get fresh services
        $this->moduleInfo->reloadConfig();
        $newServices = $this->moduleInfo->getServices();

        // Remove bindings that no longer exist in new config
        foreach ($oldServices as $abstract => $_) {
            if (!isset($newServices[$abstract])) {
                $this->container->forget($abstract);
            }
        }

        // Rebind updated or new services
        foreach ($newServices as $abstract => $concrete) {
            if ($this->container->bound($abstract)) {
                $this->container->rebind($abstract, $concrete);
            } else {
                $this->container->bind($abstract, $concrete);
            }
        }
    }

    /**
     * Initialize the module-level child container.
     *
     * The child container delegates to the Application container as parent,
     * allowing module-specific bindings to override or extend application services.
     * Module metadata bindings (from package.php 'services' key) are registered
     * automatically if present.
     *
     * Security: The child container blocks resolution of internal system classes
     * (Application, Distributor, Standalone, Domain, Container, Module, and
     * internal sub-components) and blocks parent traversal to prevent module
     * code from navigating to the Application-level container.
     */
    private function initializeContainer(): void
    {
        $parentContainer = $this->distributor->getContainer();

        if ($parentContainer instanceof Container) {
            $this->container = new Container($parentContainer);
        } elseif ($parentContainer !== null) {
            // Parent is a ContainerInterface but not our Container — wrap it
            $this->container = new Container($parentContainer);
        }

        // Register module-specific service bindings from ModuleInfo
        // These come from the 'services' key in the module's package.php
        if ($this->container !== null) {
            // ── Security: block resolution of internal system classes ──
            // Module code must not be able to resolve framework internals
            // from the DI container. These classes are registered in the
            // Application-level (parent) container and would otherwise be
            // accessible via parent-container delegation.
            $this->container->blockAbstracts([
                Application::class,
                Container::class,
                Standalone::class,
                Domain::class,
                Distributor::class,
                self::class,
                Controller::class,
                Distributor\ModuleRegistry::class,
                Distributor\ModuleScanner::class,
                RouteDispatcher::class,
                Distributor\PrerequisiteResolver::class,
                Distributor\MiddlewarePipeline::class,
                Distributor\MiddlewareGroupRegistry::class,
                PluginManager::class,
            ]);

            // Block parent traversal so module code cannot reach the
            // Application container via $container->getParent()
            $this->container->blockParentTraversal();

            // Bind this module's ModuleInfo so child-container resolves get the local instance
            $this->container->bind(ModuleInfo::class, fn () => $this->moduleInfo);

            foreach ($this->moduleInfo->getServices() as $abstract => $concrete) {
                $this->container->bind($abstract, $concrete);
            }
        }
    }

    /**
     * Create a new Agent instance for this module.
     * Uses the DI Container if available, falls back to direct instantiation.
     *
     * @return Agent
     */
    private function createAgent(): Agent
    {
        $container = $this->getContainer();
        if ($container) {
            return $container->make(Agent::class, ['module' => $this]);
        }
        return new Agent($this);
    }

    /**
     * Create a new ThreadManager instance.
     * Uses the DI Container if available, falls back to direct instantiation.
     *
     * @return ThreadManager
     */
    private function createThreadManager(): ThreadManager
    {
        $container = $this->getContainer();
        if ($container) {
            return $container->make(ThreadManager::class);
        }
        return new ThreadManager();
    }
}
