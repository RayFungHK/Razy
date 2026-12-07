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
use Razy\Asset\Assets;
use Razy\Authz\Denial as AuthzDenial;
use Razy\Authz\Gate as AuthzGate;
use Razy\Authz\Identity as AuthzIdentity;
use Razy\Authz\Middleware as AuthzMiddleware;
use Razy\Compiler\BootCompiler;
use Razy\Config\ConfigLoader;
use Razy\Contract\ContainerInterface;
use Razy\Contract\DistributorInterface;
use Razy\Contract\SessionInterface;
use Razy\Csrf\CsrfDoor;
use Razy\Database\MigrationManager;
use Razy\Database\ModuleDatabaseConnector;
use Razy\Distributor\ModuleRegistry;
use Razy\Distributor\ModuleScanner;
use Razy\Distributor\ModuleVersionGuard;
use Razy\Distributor\ModuleVersionResolver;
use Razy\Distributor\PrerequisiteResolver;
use Razy\Distributor\RouteDispatcher;
use Razy\Exception\ConfigurationException;
use Razy\Exception\ModuleVersionException;
use Razy\Health\HealthRegistry;
use Razy\Http\NotFoundHandler;
use Razy\Http\Request;
use Razy\Http\RequestContext;
use Razy\Http\RequestResolver;
use Razy\Http\RequestUrl;
use Razy\Http\SecurityHeaders;
use Razy\Module\ModuleStatus;
use Razy\Session\SessionDoor;
use Razy\Session\SessionFactory;
use Razy\Setup\WizardRunner;
use Razy\Template\IncludeResolver;
use Razy\Util\NetworkUtil;
use Razy\Util\PathUtil;
use Throwable;
use WeakReference;

/**
 * Class Distributor.
 *
 * Core routing and module management engine for a Razy site. A Distributor represents
 * a single site distribution (identified by code + tag), responsible for:
 * - Scanning, loading, and initializing modules from the configured source path
 * - Managing module lifecycle (pending -> processing -> loaded) with dependency resolution
 * - Route registration, matching, and dispatching (standard, lazy, shadow, CLI scripts)
 * - Cross-module API communication and event emission
 * - Session management, data path resolution, and package prerequisite validation
 *
 * @class Distributor
 */
class Distributor implements DistributorInterface
{
    /** @var string The distribution code from dist.php configuration */
    private string $code = '';

    /** @var array<string, string> RZ-35: dist.php module pins, module code => version folder or semver constraint */
    private array $requires = [];

    /** @var bool Whether to also scan the shared/module folder for global modules */
    private bool $globalModule = false;

    /** @var bool Strict mode: throw errors for missing closure/route files */
    private bool $strict = false;

    /** @var string Filesystem path to the distributor's configuration folder (sites/) */
    private string $folderPath = '';

    /** @var string Filesystem path where modules are loaded from (may differ from folderPath) */
    private string $moduleSourcePath = '';

    /** @var Template|null Lazy-initialized global Template instance shared across modules */
    private ?Template $globalTemplate = null;

    /** @var array<string, array{domain: string, dist: string}> Cross-site data mapping configuration */
    private array $dataMapping = [];

    /** @var bool Whether unmatched requests fall back to index.php for route matching */
    private bool $fallback = true;

    /**
     * CSRF posture parsed from dist.php (CSRF-RAIL.md L1): 'on' | 'off'.
     * Missing key = 'off' (upgrade-neutral); the UNARMED noise lives with
     * `validate`, not with a stored flag — this is config, read once.
     */
    private string $csrfMode = 'off';

    /** @var bool COMPILE-ON-DEPLOY (M2): dist.php 'compiled_boot' opt-in */
    private bool $compiledBoot = false;

    /** @var string|null RZ-04: dist.php 'origin' — canonical scheme://host[:port] for absolute URLs */
    private ?string $canonicalOrigin = null;

    /** @var bool RZ-32: dist.php 'auto_escape' — HTML-escape `{$tag}` unless the dist sets false */
    private bool $autoEscape = true;

    /** RZ-27: the site layout include spec, or null */
    private ?string $layout = null;

    /** RZ-28: .rzx components (dist.php 'rzx'), built at boot */
    private ?Rzx\Host $rzx = null;

    /** RZ-11: INCLUDE resolution (dist.php 'templates': @layout/ folder, strict includes) */
    private ?IncludeResolver $includeResolver = null;

    /** @var SecurityHeaders RZ-10: dist.php 'security_headers' + the request's CSP nonce */
    private SecurityHeaders $securityHeaders;

    /** @var Assets RZ-09: dist.php 'assets' — hashed URLs, importmap, /webassets/ server */
    private Assets $assets;

    /** @var array<string, mixed>|null RZ-05: dist.php 'session' (null = not configured) */
    private ?array $sessionConfig = null;

    /** @var SessionInterface|null RZ-05: the dist's one session, built on first use */
    private ?SessionInterface $session = null;

    /** @var bool Whether the full module lifecycle has completed (matchRoute ran) */
    private bool $coreInitialized = false;

    private ?Closure $autoloader = null;

    /**
     * In-process memo for moduleReady() (dossier MODULE-LIFECYCLE.md L1):
     * readiness is derived from the migration ledger, so it cannot change
     * within one request — but the route gate may ask per route match.
     * NOT a stored flag: gone when the process is.
     *
     * @var array<string, bool>
     */
    private array $readinessMemo = [];

    // --- Extracted sub-objects (Phase 2 refactoring) ---

    /** @var ModuleRegistry Module tracking, lookup, API registration, and lifecycle management */
    private ModuleRegistry $registry;

    /** @var ModuleScanner Filesystem scanning, manifest caching, module autoloading */
    private ModuleScanner $scanner;

    /** @var RouteDispatcher Route registration, matching, and dispatching */
    private RouteDispatcher $router;

    /** @var PrerequisiteResolver Package prerequisite tracking and conflict detection */
    private PrerequisiteResolver $prerequisites;

    /** @var ConfigLoader Configuration file loader (injectable for testing) */
    private ConfigLoader $configLoader;

    /** @var AuthzGate dist-wide ability registry (AUTHZ-RAIL; inert until a route declares one) */
    private AuthzGate $authzGate;

    /** @var AuthzIdentity RZ-06: request-scoped principal (inert until a module registers a resolver) */
    private AuthzIdentity $authzIdentity;

    /** @var AuthzDenial RZ-06: the dist's refusal answer (dist.php 'authz', pluggable renderer) */
    private AuthzDenial $authzDenial;

    /** RZ-12: the request-resolver stage (host/tenant), run before the route table */
    private RequestResolver $requestResolver;

    /** RZ-56: the dist's not-found answer (`$agent->onNotFound()`), run when no route matched */
    private ?NotFoundHandler $notFoundHandler = null;

    /** RZ-12: this request's context, rebuilt by beginResponse() on every request */
    private ?RequestContext $requestContext = null;

    /** RZ-13: readiness checks answered at /_razy/ready ($agent->addHealthCheck()) */
    private HealthRegistry $healthChecks;

    /**
     * Distributor constructor.
     *
     * @param string $distCode The folder path of the distributor
     * @param string $tag The distributor tag
     * @param Domain|null $domain The Domain Instance
     * @param string $urlPath The URL path of the distributor
     * @param string $urlQuery The URL Query string
     * @param ConfigLoader|null $configLoader Optional config loader (defaults to new ConfigLoader)
     *
     * @throws Throwable
     */
    public function __construct(private string $distCode, private readonly string $tag = '*', private readonly ?Domain $domain = null, private readonly string $urlPath = '', private string $urlQuery = '/', ?ConfigLoader $configLoader = null)
    {
        $this->configLoader = $configLoader ?? new ConfigLoader();

        $this->folderPath = PathUtil::append(SITES_FOLDER, $distCode);
        $this->urlQuery = PathUtil::tidy($this->urlQuery, false, '/');

        if (!$this->urlQuery || !\str_starts_with($this->urlQuery, '/')) {
            $this->urlQuery = '/' . \ltrim($this->urlQuery, '/');
        }

        $config = $this->loadAndValidateConfig();
        $config = $this->resolveConfigMapping($config);
        $this->parseModuleRequirements($config);
        $this->parseDataMappings($config);
        $this->resolveModuleSourcePath($config);

        $this->globalModule = (bool) ($config['global_module'] ?? false);
        $this->strict = (bool) ($config['strict'] ?? false);
        $this->fallback = (bool) ($config['fallback'] ?? true);

        // CSRF-RAIL L1: one key arms the shipped engine for the whole dist.
        // Missing/off keeps today's behavior EXACTLY (upgrade-neutral) but
        // `validate` prints UNARMED loudly; anything else is a config lie
        // and dies at boot, not silently in the middleware.
        $csrfRaw = $config['csrf'] ?? 'off';
        if (!\is_string($csrfRaw) || !\in_array($csrfRaw, ['on', 'off'], true)) {
            throw new ConfigurationException(
                "dist.php 'csrf' must be the string 'on' or 'off' for dist '{$distCode}', got: "
                . (\is_scalar($csrfRaw) ? \var_export($csrfRaw, true) : \get_debug_type($csrfRaw)),
            );
        }
        $this->csrfMode = $csrfRaw;

        // COMPILE-ON-DEPLOY (M2): opt-in door — dist.php 'compiled_boot' =>
        // true. Default absent/false = today's boot, byte for byte.
        $this->compiledBoot = (bool) ($config['compiled_boot'] ?? false);

        // RZ-04: canonical origin. When set, getSiteURL() builds absolute URLs
        // from it instead of the request Host, so a spoofed Host header cannot
        // leak into links, redirects or e-mails. Absent = today's behaviour.
        if (isset($config['origin'])) {
            $origin = \is_string($config['origin']) ? Request::normalizeOrigin($config['origin']) : null;
            if (null === $origin) {
                throw new ConfigurationException(
                    "dist.php 'origin' must be a bare http(s) origin like 'https://app.example.com' for dist '{$distCode}'.",
                );
            }
            $this->canonicalOrigin = $origin;
        }

        // RZ-32: template auto-escape. Absent = true. Explicit false keeps
        // raw `{$tag}` output for a dist that still needs it.
        $this->autoEscape = Template::autoEscapeFromConfig($config, $distCode);

        // RZ-11: INCLUDE paths. `@layout/…` reads the dist's shared layout folder
        // (default `layout/` next to dist.php); a path that does not resolve throws
        // unless 'templates' => ['strict_include' => false] (deprecated).
        $this->includeResolver = IncludeResolver::fromConfig($config, $distCode, $this->folderPath);

        // RZ-27: one layout per site. 'layout' => 'site' means @layout/site.tpl;
        // Controller::render() renders a page into it. Absent = no layout.
        $this->layout = self::layoutFromConfig($config, $distCode);

        // RZ-28: .rzx components. Absent = dev mode; components compile on first use
        // into DATA_FOLDER/compiled/rzx/<dist>. 'mode' => 'compiled' never compiles.
        $this->rzx = Rzx\Host::fromConfig(
            $config,
            $distCode,
            \defined('DATA_FOLDER') ? DATA_FOLDER : \sys_get_temp_dir(),
            fn (): array => \array_values(\array_map(
                static fn (Module $m): ModuleInfo => $m->getModuleInfo(),
                \array_filter($this->registry->getModules(), static fn (Module $m): bool => \in_array($m->getStatus(), [ModuleStatus::InQueue, ModuleStatus::Loaded], true)),
            )),
            fn (): string => $this->getSiteURL(),
        );

        // RZ-10: security headers on every response. Absent = a baseline that
        // never breaks a page (nosniff, referrer policy, same-origin framing);
        // false opts out. Checked here so a typo dies at boot.
        $this->securityHeaders = SecurityHeaders::fromConfig($config, $distCode);

        // RZ-09: web assets. Absent = hashed URLs and the importmap for
        // {@asset}/{@importmap}; PHP serves /webassets/ only when 'serve' is on.
        $this->assets = Assets::fromConfig($config, $distCode)->bind(
            fn (): array => Assets::moduleRoots($this->registry->getModules()),
            fn (): string => $this->getSiteURL(),
        );

        // RZ-05: one session per dist (driver + cookie from dist.php 'session').
        // Checked at boot so a typo dies here, not on the first request.
        if (isset($config['session'])) {
            SessionFactory::validate($config['session'], $distCode);
            $this->sessionConfig = $config['session'];
        }

        $this->initializeSubComponents((bool) ($config['autoload'] ?? false));

        if ('on' === $this->csrfMode) {
            CsrfDoor::arm($this);
        } elseif (null !== $this->sessionConfig) {
            SessionDoor::arm($this);
        }

        // RZ-12: the request-resolver stage, filled by $agent->resolveRequest().
        $this->requestResolver = new RequestResolver();
        // RZ-13: readiness checks, filled by $agent->addHealthCheck().
        $this->healthChecks = new HealthRegistry();

        // AUTHZ-RAIL: permanently mounted gate — no config key, no arming
        // ceremony, zero-BC: with no route ever calling Route::can() the
        // middleware passes every context through untouched (it reads
        // $context['authz'], which only a can()-declaring route produces).
        // Mounted AFTER the CSRF onion so the CSRF door answers first.
        $this->authzGate = new AuthzGate();
        $this->authzIdentity = new AuthzIdentity();
        $authz = $config['authz'] ?? [];
        if (!\is_array($authz)) {
            throw new ConfigurationException("dist.php 'authz' must be an array for dist '{$distCode}'.");
        }
        $this->authzDenial = AuthzDenial::fromConfig($authz, fn (string $moduleCode) => $this->registry->get($moduleCode));
        $this->router->addGlobalMiddleware(new AuthzMiddleware($this->authzGate, $this->authzDenial->__invoke(...), $this->authzIdentity));

        if ($container = $this->getContainer()) {
            $container->instance(AuthzGate::class, $this->authzGate);
            $container->instance(AuthzIdentity::class, $this->authzIdentity);
        }
    }

    /** RZ-52: drop the autoloader with the Distributor, so repeated boots leave none behind. */
    public function __destruct()
    {
        if ($this->autoloader !== null) {
            \spl_autoload_unregister($this->autoloader);
        }
    }

    /**
     * RZ-27: read dist.php 'layout'. A bare name (`site`) is `@layout/site.tpl`;
     * an `@layout/…` spec is used as given.
     *
     * @param array<string, mixed> $config
     *
     * @throws ConfigurationException
     */
    public static function layoutFromConfig(array $config, string $distCode): ?string
    {
        $value = $config['layout'] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || !\preg_match('/^(?:@layout\/[\w.\/-]+|[\w-]+)$/', $value)) {
            throw new ConfigurationException("dist.php 'layout' must be a layout name like 'site' or an '@layout/…' path for dist '{$distCode}'.");
        }

        return \str_starts_with($value, '@layout/') ? $value : '@layout/' . $value . '.tpl';
    }

    /**
     * COMPILE-ON-DEPLOY (M2): force the compiled-boot door on without
     * editing dist.php — used by the compile command's replay self-proof
     * and by the framework's own tests. Production sites flip the dist.php
     * flag; this method changes nothing on disk.
     */
    public function enableCompiledBoot(): static
    {
        $this->compiledBoot = true;

        return $this;
    }

    /**
     * Scan module directories without initializing controllers.
     *
     * Populates the module registry with scanned modules so their
     * ModuleInfo (paths, codes, webasset directories) is available,
     * but does NOT invoke require() or __onInit on any controller.
     *
     * Used by the rewrite rule compiler which only needs module metadata
     * (paths, codes) to generate webasset and data mapping rules.
     *
     * @return $this
     *
     * @throws Error
     * @throws Throwable
     */
    public function scanModules(): static
    {
        $modules = &$this->registry->getModulesRef();

        $this->scanner->scan($this->moduleSourcePath, false, $this->requires, $modules, $this->getIdentifier());
        if ($this->globalModule) {
            $this->scanner->scan(PathUtil::append(SHARED_FOLDER, 'module'), true, $this->requires, $modules, $this->getIdentifier());
        }

        return $this;
    }

    /**
     * Initial Distributor and scan the module folder.
     *
     * @return $this
     *
     * @throws Error
     * @throws Throwable
     */
    public function initialize(bool $initialOnly = false): static
    {
        $this->registerAutoloader();
        // Load all modules into the pending list from the configured module source path
        $modules = &$this->registry->getModulesRef();

        // COMPILE-ON-DEPLOY (M2): opt-in compiled boot — the deploy-time snapshot replays the
        // module manifest and every declaration table; only its freshness checks run here. Any miss
        // (flag off, artifact gone, stale fingerprint, schema/version drift) drops to the exact legacy
        // assembly below — staleness can only cost speed, never correctness. Lifecycle stages after
        // assembly (prepare/validate) run identically for both paths.
        if ($this->compiledBoot && ($boot = BootCompiler::usableData($this)) !== null) {
            $this->assembleCompiled($boot, $modules);
        } else {
            $this->scanner->scan($this->moduleSourcePath, false, $this->requires, $modules, $this->getIdentifier());
            if ($this->globalModule) {
                $this->scanner->scan(PathUtil::append(SHARED_FOLDER, 'module'), true, $this->requires, $modules, $this->getIdentifier());
            }

            // Enable-list (MODULE-LIFECYCLE.md Q5): config/<dist>/modules.php is the
            // CLI-written, git-tracked enable/disable ledger. Absent file = every
            // listed module is enabled — today's distributors behave identically.
            $this->applyEnableList();

            // RZ-35: pins name real modules, and every 'require' holds for the loaded versions.
            $this->warnUnknownPins();
            $this->checkRequiredVersions();

            // Put all modules into queue by priority with its require module.
            foreach ($this->registry->getModules() as $module) {
                if ($module->getStatus() === ModuleStatus::Disabled) {
                    continue; // operator-disabled: visible in the registry, never initialized
                }

                $this->require($module);
            }

            // Fail-loud (MODULE-LIFECYCLE.md L0): modules skipped because a declared
            // 'require' dependency was absent or failed used to vanish with zero
            // diagnostics — the silent-failure class the ERP audit named as hardest
            // to debug. Mirror the await-unresolved warning below (same file, same
            // shape) for every module left unqueued by an unsatisfied require.
            foreach ($this->registry->getModules() as $module) {
                if ($module->getStatus() === ModuleStatus::InQueue || $module->getStatus() === ModuleStatus::Disabled) {
                    continue; // queued, or deliberately disabled by the operator (not an accident)
                }

                $missing = [];
                foreach ($module->getModuleInfo()->getRequire() as $depCode => $depVersion) {
                    $dep = $this->registry->get($depCode);
                    if ($dep === null || $dep->getStatus() !== ModuleStatus::InQueue) {
                        $missing[] = $depCode;
                    }
                }

                if ($missing !== []) {
                    \trigger_error(
                        'Razy: Module \'' . $module->getModuleInfo()->getCode() . '\' was NOT loaded — its \'require\' '
                        . 'dependenc' . (\count($missing) === 1 ? 'y' : 'ies') . ' never loaded: ' . \implode(', ', $missing)
                        . '. Either install/enable them, or the key is misspelled — the manifest key is \'require\' (singular).',
                        E_USER_WARNING,
                    );
                }
            }
        }

        // Only trigger __onInit stage
        if ($initialOnly) {
            return $this;
        }

        // Preparation Stage, __onLoad event
        $this->registry->setQueue(\array_filter($this->registry->getQueue(), function (Module $module) {
            // Remove modules that fail the preparation/load phase
            if (!$module->prepare()) {
                return false;
            }
            return true;
        }));

        // Validation Stage, __onRequire event
        $this->registry->setQueue(\array_filter($this->registry->getQueue(), function (Module $module) {
            // Remove modules that fail validation (e.g., missing dependencies)
            if (!$module->validate()) {
                return false;
            }

            return true;
        }));

        return $this;
    }

    /**
     * Autoload the class from the distributor's module library folder.
     *
     * @param string $className
     */
    public function autoload(string $className): bool
    {
        return $this->scanner->autoload($className, $this->registry->getModules(), $this->code);
    }

    /**
     * Get the distributor data folder file path, the path contains site config and file storage.
     *
     * @param string $module
     * @param bool $isURL
     */
    public function getDataPath(string $module = '', bool $isURL = false): string
    {
        if ($isURL) {
            return PathUtil::append($this->getSiteURL(), 'data', $module);
        }
        return PathUtil::append(DATA_FOLDER, $this->getIdentity(), $module);
    }

    /**
     * Get the distributor identity, the identity contains the domain and its code.
     */
    public function getIdentity(): string
    {
        if (!$this->domain) {
            return $this->code;
        }
        return $this->domain->getDomainName() . '-' . $this->code;
    }

    /**
     * Set the cookie path and start the session.
     */
    public function setSession(): static
    {
        if (RuntimeMode::isSimulatedWeb()) {
            // RZ-15: the test client keeps $_SESSION between its requests; the
            // native session would warn (CLI output already sent headers).
            $_SESSION ??= [];
        } elseif (WEB_MODE && !$this->requestResolver->isSessionless($this->urlQuery)) {
            \session_set_cookie_params([
                'lifetime' => 0,
                'path' => \defined('RELATIVE_COOKIE_PATH') ? RELATIVE_COOKIE_PATH : '/',
                // Host-only cookie: omit Domain (empty string). Never Domain=.apex.
                'domain' => '',
                'secure' => !empty($_SERVER['HTTPS']),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            \session_name($this->code);
            \session_start();
        }

        return $this;
    }

    /**
     * Match the registered route and execute the matched path.
     *
     * @return bool
     *
     * @throws Throwable
     */
    public function matchRoute(): bool
    {
        if (!$this->domain) {
            return false;
        }

        $this->beginResponse();

        // Framework-owned setup door (MODULE-LIFECYCLE.md L4): answered
        // before session, lifecycle, or route table — the wizard is not a
        // module and pre-dates module readiness by definition.
        if ($this->handleWizardRequest($this->urlQuery)) {
            return true;
        }

        // RZ-09: a module's web asset, before the session and the route table.
        // A worker's first request must finish the lifecycle (dispatch() needs
        // it), so there the asset is answered after notifyReady() below.
        $worker = \defined('WORKER_MODE') && WORKER_MODE;
        if (!$worker && $this->assets->serve($this->urlQuery)) {
            return true;
        }

        // RZ-13: readiness probe, before the session (a probe must not open one).
        if (!$worker && $this->answeredReadiness()) {
            return true;
        }

        $this->setSession();

        // Execute all await functions and notify ready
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

        if ($worker && ($this->assets->serve($this->urlQuery) || $this->answeredReadiness())) {
            $this->coreInitialized = true;

            return true;
        }

        // RZ-12: the resolver stage may answer (404, redirect) before any route runs.
        if ($this->answeredByResolvers()) {
            $this->coreInitialized = true;

            return true;
        }

        $result = $this->router->matchRoute($this->urlQuery, $this->getSiteURL(), $this->registry)
            || $this->getNotFoundHandler()->respond($this->getRequestContext());

        // Core initialized (full lifecycle done): this gates the dispatch() fast path.
        $this->coreInitialized = true;

        return $result;
    }

    /**
     * Lightweight route dispatch for worker mode (skips lifecycle overhead).
     *
     * Bypasses session_start(), processAwaits(), and notifyReady() — all of
     * which are only needed on the first request when the module graph is
     * being assembled. On subsequent worker requests the object graph is
     * already fully initialised, so we go straight to route matching.
     *
     * @param string $urlQuery The URL query to dispatch
     *
     * @return bool True if a matching route was found and executed
     *
     * @throws Throwable
     */
    public function dispatch(string $urlQuery): bool
    {
        if (!$this->domain) {
            return false;
        }

        // Guard: worker-only fast path — prevents bypassing the full module
        // lifecycle (initialize → matchRoute) which registers routes and
        // middleware. Without this, an attacker could call dispatch() directly
        // to inject routes or hijack module closures.
        if (!\defined('WORKER_MODE') || !WORKER_MODE) {
            throw new ConfigurationException(
                'Distributor::dispatch() is restricted to worker mode. Use matchRoute() for standard requests.',
            );
        }

        if (!$this->coreInitialized) {
            throw new ConfigurationException(
                'Core not initialized. The full module lifecycle (matchRoute) must complete before worker dispatch.',
            );
        }

        $this->urlQuery = PathUtil::tidy($urlQuery, false, '/');
        if (!$this->urlQuery || !\str_starts_with($this->urlQuery, '/')) {
            $this->urlQuery = '/' . \ltrim($this->urlQuery, '/');
        }

        $this->beginResponse();

        // Worker-mode requests reach the setup door through this fast path
        // too — one door per channel, same runner, same rails.
        if ($this->handleWizardRequest($this->urlQuery)) {
            return true;
        }

        if ($this->assets->serve($this->urlQuery) || $this->answeredReadiness()) {
            return true;
        }

        // Reset stale route metadata from previous request
        $this->router->resetRoutedInfo();

        if ($this->answeredByResolvers()) {
            return true;
        }

        return $this->router->matchRoute($this->urlQuery, $this->getSiteURL(), $this->registry)
            || $this->getNotFoundHandler()->respond($this->getRequestContext());
    }

    /**
     * Compute a fingerprint of the distributor's configuration state.
     *
     * Used by Domain's distributor cache to detect whether the dist.php config
     * or module files have changed on disk since the distributor was built.
     * When the fingerprint changes, the cached distributor is invalidated and
     * rebuilt from scratch (hot-reload).
     *
     * The fingerprint covers:
     * - dist.php file modification time
     * - Module source directory modification time
     * - Shared module directory modification time (if global_module is enabled)
     *
     * @return string MD5 hash representing current config state
     */
    public function getConfigFingerprint(): string
    {
        $parts = [];

        // dist.php mtime
        $distFile = PathUtil::append($this->folderPath, 'dist.php');
        if (\is_file($distFile)) {
            $parts[] = (string) \filemtime($distFile);
        }

        // Module source directory mtime (catches added/removed module folders)
        if (\is_dir($this->moduleSourcePath)) {
            $parts[] = (string) \filemtime($this->moduleSourcePath);
        }

        // Shared module directory mtime (if global modules enabled)
        if ($this->globalModule && \defined('SHARED_FOLDER')) {
            $sharedModulePath = PathUtil::append(SHARED_FOLDER, 'module');
            if (\is_dir($sharedModulePath)) {
                $parts[] = (string) \filemtime($sharedModulePath);
            }
        }

        return \md5(\implode('|', $parts));
    }

    /**
     * Check if global module loading is enabled for this distributor.
     */
    public function isGlobalModule(): bool
    {
        return $this->globalModule;
    }

    /**
     * Execute an internal API call via CLI process.
     * Uses Razy.phar bridge command for isolated execution to avoid class namespace conflicts.
     *
     * @param string $moduleCode The target module code
     * @param string $command The API command to execute
     * @param array $args Arguments to pass to the command
     *
     * @return mixed The result from the module's API command, or null if proc_open is unavailable
     *
     * @throws ConfigurationException If the module is not available or the CLI bridge process fails
     */
    public function executeInternalAPI(string $moduleCode, string $command, array $args = []): mixed
    {
        $module = $this->registry->getLoadedAPIModule($moduleCode);
        if (!$module) {
            throw new ConfigurationException("Module '$moduleCode' not available.");
        }

        // Check if proc_open is available for CLI process isolation
        if (!\function_exists('proc_open') || \in_array('proc_open', \explode(',', \ini_get('disable_functions')), true)) {
            return null;
        }

        // Execute via CLI bridge for process isolation
        $pharFile = SYSTEM_ROOT . DIRECTORY_SEPARATOR . PHAR_FILE;

        // Serialize API call data and spawn an isolated CLI bridge process
        $payload = \json_encode([
            'dist' => $this->code,
            'module' => $module->getModuleInfo()->getCode(),
            'command' => $command,
            'args' => $args,
        ]);

        // Open process with stdout and stderr pipes for capturing output
        $process = \proc_open(
            [PHP_BINARY, $pharFile, 'bridge', $payload],
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new ConfigurationException('Failed to spawn CLI bridge process');
        }

        // Read process output, close pipes, and parse the JSON response
        $output = \stream_get_contents($pipes[1], 10 * 1024 * 1024);
        $error = \stream_get_contents($pipes[2], 1024 * 1024);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($process);

        $response = \json_decode($output, true);
        if (!\is_array($response)) {
            throw new ConfigurationException('Invalid CLI bridge response: ' . ($error ?: $output));
        }

        if (!($response['ok'] ?? false)) {
            throw new ConfigurationException($response['error'] ?? 'Unknown CLI bridge error');
        }

        return $response['data'] ?? null;
    }

    /**
     * Get the distributor code.
     */
    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Get the Domain instance that owns this Distributor.
     */
    public function getDomain(): ?Domain
    {
        return $this->domain;
    }

    /**
     * Get the DI container from the Application via the Domain chain.
     *
     * @return ContainerInterface|null The Container instance, or null if no Domain is set
     */
    public function getContainer(): ?ContainerInterface
    {
        return $this->domain?->getApplication()->getContainer();
    }

    /**
     * Get the ModuleRegistry sub-object for direct module management access.
     */
    public function getRegistry(): ModuleRegistry
    {
        return $this->registry;
    }

    /**
     * Get the RouteDispatcher sub-object for direct route management access.
     */
    public function getRouter(): RouteDispatcher
    {
        return $this->router;
    }

    /**
     * Get the dist-wide authorization gate (AUTHZ-RAIL). Modules declare
     * ability predicates through Agent::addAuthzAbility(); routes
     * reference them by name via Route::can().
     */
    public function getAuthzGate(): AuthzGate
    {
        return $this->authzGate;
    }

    /**
     * RZ-06: the dist's request-scoped principal. One module registers the
     * resolver via Agent::identity(); controllers read it via principal().
     */
    public function getAuthzIdentity(): AuthzIdentity
    {
        return $this->authzIdentity;
    }

    /**
     * RZ-06: the dist's refusal answer (401/403); Agent::onAuthzDenied() replaces its rendering.
     */
    public function getAuthzDenial(): AuthzDenial
    {
        return $this->authzDenial;
    }

    /**
     * RZ-12: the dist's request-resolver stage (`$agent->resolveRequest()`).
     */
    public function getRequestResolver(): RequestResolver
    {
        return $this->requestResolver;
    }

    /**
     * RZ-13: the dist's readiness checks (`$agent->addHealthCheck()`), run at /_razy/ready.
     */
    public function getHealthChecks(): HealthRegistry
    {
        return $this->healthChecks;
    }

    /**
     * RZ-12: the current request's context (host, method, path, resolved attributes).
     */
    public function getRequestContext(): RequestContext
    {
        return $this->requestContext ??= RequestContext::fromGlobals($this->urlQuery);
    }

    /** RZ-56: the dist's not-found answer (`$agent->onNotFound()`). */
    public function getNotFoundHandler(): NotFoundHandler
    {
        return $this->notFoundHandler ??= new NotFoundHandler();
    }

    /**
     * Get the PrerequisiteResolver sub-object for package prerequisite management.
     */
    public function getPrerequisites(): PrerequisiteResolver
    {
        return $this->prerequisites;
    }

    /**
     * Get the ModuleScanner sub-object for filesystem scanning access.
     */
    public function getScanner(): ModuleScanner
    {
        return $this->scanner;
    }

    /**
     * Get the distributor tag (e.g., 'dev', '1.0.0', 'default', '*')
     * The tag can be a label (dev, prod), a version (1.0.0), or 'default'.
     */
    public function getTag(): string
    {
        return $this->tag;
    }

    /**
     * Get the full distributor identifier in format "code@tag"
     * For cross-distributor communication, this uniquely identifies
     * the specific distributor instance.
     *
     * Examples:
     * - "siteB@dev" - dev tag
     * - "siteA@1.0.0" - version as tag
     * - "siteC@default" - default tag
     *
     * @param bool $shorthand If true, omit @default suffix (returns "siteB" instead of "siteB@default")
     */
    public function getIdentifier(bool $shorthand = false): string
    {
        if ($shorthand && $this->tag === 'default') {
            return $this->code;
        }
        return $this->code . '@' . $this->tag;
    }

    /**
     * Get the distributor configuration folder path (where dist.php is located).
     * This is always in the sites/ directory.
     */
    public function getFolderPath(): string
    {
        return $this->folderPath;
    }

    /**
     * Get the module source path (where modules are loaded from).
     * This can be different from folderPath when module_path is configured in dist.php.
     * Useful for organizing modules in a shared location within the project.
     *
     * @return string
     */
    public function getModuleSourcePath(): string
    {
        return $this->moduleSourcePath;
    }

    /**
     * Check if a custom module source path is configured.
     *
     * @return bool
     */
    public function hasCustomModuleSourcePath(): bool
    {
        return $this->moduleSourcePath !== $this->folderPath;
    }

    /**
     * Check if strict mode is enabled.
     * In strict mode, missing closure/route files throw errors instead of returning null.
     *
     * @return bool
     */
    public function isStrict(): bool
    {
        return $this->strict;
    }

    /**
     * RZ-05: the dist's one session — the store the CSRF door, modules and
     * any service sharing it (key: sha256 of the cookie) all use. Built from
     * dist.php 'session' on first call; mounted on every route when the dist
     * configures 'session' or arms CSRF.
     */
    public function getSession(): SessionInterface
    {
        return $this->session ??= SessionFactory::create($this->sessionConfig ?? [], $this->getCode());
    }

    /**
     * Whether this dist armed the CSRF door (dist.php `'csrf' => 'on'`).
     *
     * CSRF-RAIL.md L1 — read by `validate` for the posture report and by
     * anyone who needs the truth without inspecting middleware internals.
     */
    public function isCsrfArmed(): bool
    {
        return 'on' === $this->csrfMode;
    }

    /**
     * Get the distributor URL path.
     *
     * @return string
     */
    public function getSiteURL(): string
    {
        if (null !== $this->canonicalOrigin) {
            $relativeRoot = \defined('RELATIVE_ROOT') ? RELATIVE_ROOT : '';

            return PathUtil::tidy(PathUtil::append($this->canonicalOrigin, $relativeRoot, $this->urlPath), false, '/');
        }

        // RZ-18: the current request's root (a worker serves many hosts), not the boot constant.
        $root = RequestUrl::current()?->razyUrlRoot() ?? (\defined('RAZY_URL_ROOT') ? RAZY_URL_ROOT : null);
        if (null === $root) {
            return '';
        }

        return PathUtil::tidy(PathUtil::append($root, $this->urlPath), false, '/');
    }

    /**
     * The dist's canonical origin from dist.php 'origin' (normalised), or null when not configured.
     *
     * @return string|null
     */
    public function getCanonicalOrigin(): ?string
    {
        return $this->canonicalOrigin;
    }

    /**
     * Get the data mapping.
     *
     * @return array
     */
    public function getDataMapping(): array
    {
        return $this->dataMapping;
    }

    /**
     * This request's CSP nonce (RZ-10); templates read it as `{$csp_nonce}`.
     *
     * @return string
     */
    public function getCspNonce(): string
    {
        return $this->securityHeaders->nonce();
    }

    /**
     * The dist's web assets (dist.php 'assets', RZ-09): hashed URLs, importmap.
     */
    public function getAssets(): Assets
    {
        return $this->assets;
    }

    /**
     * The dist's security headers (dist.php 'security_headers', RZ-10).
     */
    public function getSecurityHeaders(): SecurityHeaders
    {
        return $this->securityHeaders;
    }

    /**
     * Whether this dist HTML-escapes `{$tag}` output (dist.php 'auto_escape', RZ-32).
     * Omitted key is on. Explicit false is the opt-out.
     *
     * @return bool
     */
    public function isAutoEscape(): bool
    {
        return $this->autoEscape;
    }

    /**
     * Check if fallback routing to index.php is enabled.
     *
     * When enabled, unmatched requests under this distributor's path prefix are forwarded
     * to index.php for PHP route matching. When disabled, unmatched requests that do not
     * correspond to an existing file or directory will return 404 at the server level.
     *
     * @return bool
     */
    public function getFallback(): bool
    {
        return $this->fallback;
    }

    /**
     * Get the initialized global Template entity.
     *
     * @return Template
     */
    /**
     * RZ-28: this dist's `.rzx` setup (component namespaces, functions, cache).
     */
    public function rzx(): Rzx\Host
    {
        return $this->rzx ??= Rzx\Host::fromConfig([], $this->getCode(), \defined('DATA_FOLDER') ? DATA_FOLDER : \sys_get_temp_dir(), fn (): array => []);
    }

    public function getGlobalTemplateEntity(): Template
    {
        if (!$this->globalTemplate) {
            $this->globalTemplate = (new Template())->setAutoEscape($this->autoEscape)->setIncludeResolver($this->includeResolver ?? new IncludeResolver())->setLayout($this->layout);
        }

        return $this->globalTemplate;
    }

    /**
     * Is this module's schema ready to serve? (dossier MODULE-LIFECYCLE.md Q1:
     * ready is DERIVED, never stored — `ready := declared migrations all
     * applied`, read from the M0-M4 ledger every time, memoized only within
     * this process.)
     *
     * - A module that is absent, disabled, failed, or still Pending is not
     *   ready (false, quiet — the predicate answers, gate decisions are the
     *   caller's).
     * - A module with no `migration/` directory has nothing declared, so it is
     *   vacuously ready once loaded — no DB touch at all (O(1)).
     * - DB trouble is LOUD: the config-connect cause throws (a lying false
     *   here is how the ERP's six `$installed` flags were born).
     *
     * Checksum DRIFT is deliberately not folded into this answer — drift is
     * the `migrate --status` deploy gate's fail-loud business (see
     * MigrationManager::isUpToDate), not a per-request readiness question.
     *
     * @throws Exception\DatabaseException When the module's declared database cannot be resolved
     */
    public function moduleReady(string $code): bool
    {
        if (\array_key_exists($code, $this->readinessMemo)) {
            return $this->readinessMemo[$code];
        }

        $module = $this->registry->get($code);

        // POSITIVE whitelist, not a blacklist: a module blocked mid-require
        // after standby() sits in Processing — a "bad states" exclusion list
        // let exactly that through (caught live by the L2 dogfood: a
        // peer-disabled dependent showed READY=yes while the boot warning
        // named it NOT loaded). Only a queued-or-loaded module can answer.
        if ($module === null || !\in_array($module->getStatus(), [ModuleStatus::InQueue, ModuleStatus::Loaded], true)) {
            return $this->readinessMemo[$code] = false;
        }

        $migrationDir = PathUtil::append($module->getModuleInfo()->getPath(), 'migration');

        if (!\is_dir($migrationDir)) {
            return $this->readinessMemo[$code] = true; // nothing declared, nothing to wait for
        }

        $db = ModuleDatabaseConnector::connect($module, $code, 'module_ready');
        $manager = new MigrationManager($db, $code);
        $manager->addPath($migrationDir);

        return $this->readinessMemo[$code] = $manager->isUpToDate();
    }

    /**
     * Give the framework wizard runner (MODULE-LIFECYCLE.md L4) the request
     * when its reserved path matches. The path is intercepted BEFORE the
     * route table — no module, whatever its alias, can shadow or impersonate
     * the setup door. Non-setup paths return false untouched.
     */
    public function handleWizardRequest(string $urlQuery): bool
    {
        if (\str_starts_with(\ltrim($urlQuery, '/'), WizardRunner::PATH_PREFIX . '/')) {
            return (new WizardRunner($this))->handle($urlQuery);
        }

        return false;
    }

    /** RZ-52: a Domain-less Distributor (runapp, Embed) autoloads module libraries itself, once; the host() autoloader serves a Domain's. */
    private function registerAutoloader(): void
    {
        if ($this->autoloader !== null || $this->domain !== null) {
            return;
        }
        $self = WeakReference::create($this);
        \spl_autoload_register($this->autoloader = static function (string $className) use ($self): void {
            $self->get()?->autoload($className);
        });
    }

    /**
     * RZ-10: start a response — a fresh CSP nonce for the templates, this dist's
     * headers made current (error pages send them too), and sent before any
     * output. Worker mode reuses the distributor, so this runs per request.
     */
    private function beginResponse(): void
    {
        $nonce = $this->securityHeaders->rotateNonce();
        $this->requestContext = RequestContext::fromGlobals($this->urlQuery);
        SecurityHeaders::setCurrent($this->securityHeaders);
        Assets::setCurrent($this->assets);
        $this->getGlobalTemplateEntity()->assign('csp_nonce', $nonce);
        // RZ-27: anchors start empty with a new marker token on every request (worker mode)
        $this->getGlobalTemplateEntity()->anchors()->reset();
        // RZ-28: this dist's .rzx host; dev freshness is checked again per request
        Rzx\Host::setCurrent($this->rzx);
        $this->rzx?->reset();
        if (RuntimeMode::isWeb()) {
            $this->securityHeaders->send();
        }
    }

    /**
     * RZ-13: answer GET /_razy/ready from this dist's checks; true when answered.
     */
    private function answeredReadiness(): bool
    {
        if (!Health::isReadyPath($this->urlQuery)) {
            return false;
        }
        Health::respondReady($this->healthChecks);

        return true;
    }

    /**
     * RZ-12: run the request resolvers; true when one answered (its Response is sent).
     */
    private function answeredByResolvers(): bool
    {
        $response = $this->requestResolver->resolve($this->getRequestContext());
        $response?->send();

        return $response !== null;
    }

    /**
     * COMPILE-ON-DEPLOY (M2): assemble the registry + route table from a
     * verified artifact. Module shells are built with the exact scanner
     * manifest data (folder/version/shared/raw module.php), declarations
     * replay through the real doors, queue order is preserved, and routes
     * load with their precomputed compiled regexes. `__onInit` is NOT
     * re-run — its recorded output stands in (see BootCompiler's contract:
     * RZ-009 keeps __onInit declaration-pure; live state belongs to the
     * __onLoad/__onRequire stages which still run in this path too).
     */
    private function assembleCompiled(array $boot, array &$modules): void
    {
        foreach ($boot['modules'] as $code => $decl) {
            $m = $decl['manifest'];
            $module = new Module($this, $m['folder'], $m['config'], $m['version'], $m['shared']);
            $module->applyDeclarations($decl);
            $modules[$code] = $module;
        }

        // Enable-list still rules (the ledger file is in the fingerprint's
        // stat set — editing it without recompiling is visible right here).
        $this->applyEnableList();
        $this->checkRequiredVersions();

        $order = $boot['queue_order'] ?? \array_keys($boot['modules']);
        foreach ($order as $code) {
            $module = $modules[$code] ?? null;
            if ($module === null || $module->getStatus() === ModuleStatus::Disabled) {
                continue;
            }
            $this->claimVersion($module);
            $this->registry->enqueue($code, $module);
        }

        $this->router->loadCompiled($boot['routes'], $modules);
        $this->router->loadCompiledNames($boot['named']);
        $this->router->loadCompiledMiddleware($boot['module_middleware']);
    }

    /**
     * Load dist.php, validate the dist code format, and return the config array.
     *
     * @return array The validated distributor configuration
     *
     * @throws ConfigurationException
     */
    private function loadAndValidateConfig(): array
    {
        if (!$configFile = \realpath(PathUtil::append($this->folderPath, 'dist.php'))) {
            throw new ConfigurationException("Missing distributor configuration file: '{$this->folderPath}/dist.php'.");
        }

        $config = $this->configLoader->load($configFile);

        if (!($config['dist'] ??= '')) {
            throw new ConfigurationException('The distributor code is empty.');
        }

        if (!\preg_match('/^[a-z][\w\-]*$/i', $config['dist'])) {
            throw new ConfigurationException("Invalid distribution code '{$config['dist']}' in '{$configFile}'. Must match pattern /^[a-z][\\w\\-]*$/i.");
        }
        $this->code = $config['dist'];

        return $config;
    }

    /**
     * Resolve config_mapping from dist.php to redirect the config folder based on the current domain and tag.
     *
     * The config_mapping array in dist.php maps domain (or domain@tag) keys to config folder identifiers:
     * - 'identifier'       — resolves to SITES_FOLDER/{distCode}:{identifier}
     * - '!/absolute/path'  — resolves to an absolute folder path
     *
     * Matching priority: exact domain@tag first, then domain-only fallback.
     * If a match is found, folderPath is updated and dist.php is reloaded from the new folder.
     *
     * @param array $config The initial distributor configuration
     *
     * @return array The final configuration (reloaded from mapped folder, or original if no mapping matched)
     *
     * @throws ConfigurationException
     */
    private function resolveConfigMapping(array $config): array
    {
        $configMapping = $config['config_mapping'] ?? [];
        if (!\is_array($configMapping) || empty($configMapping) || !$this->domain) {
            return $config;
        }

        $domainName = $this->domain->getDomainName();
        $matchKey = null;

        // Try exact match with domain@tag first, then domain-only fallback
        if (isset($configMapping[$domainName . '@' . $this->tag])) {
            $matchKey = $domainName . '@' . $this->tag;
        } elseif (isset($configMapping[$domainName])) {
            $matchKey = $domainName;
        }

        if ($matchKey === null) {
            return $config;
        }

        $mappedValue = $configMapping[$matchKey];
        if (!\is_string($mappedValue) || \strlen(\trim($mappedValue)) === 0) {
            return $config;
        }

        $mappedValue = \trim($mappedValue);

        // Resolve the config folder path
        if (\str_starts_with($mappedValue, '!')) {
            // Absolute path override
            $this->folderPath = PathUtil::fixPath(\substr($mappedValue, 1));
        } else {
            // Identifier-based: SITES_FOLDER/{distCode}:{identifier}
            $this->folderPath = PathUtil::append(SITES_FOLDER, $this->distCode . ':' . $mappedValue);
        }

        // Reload config from the mapped folder
        return $this->loadAndValidateConfig();
    }

    /**
     * RZ-35: read the module version pins for this dist.
     *
     * dist.php 'modules' maps a tag to `module code => version`; the '*' set is
     * the base and the dist tag's set overrides or adds entries. A module code at
     * the top level of 'modules' counts as part of '*'. A version is a folder
     * name (`default`, `dev`, `1.4.0`), `*` (the highest version) or a semver
     * constraint (`^1.4`); see ModuleVersionResolver.
     *
     * @param array $config The distributor configuration
     *
     * @throws ConfigurationException When a pin is not a string
     */
    private function parseModuleRequirements(array $config): void
    {
        $modules = $config['modules'] ?? [];
        if (!\is_array($modules)) {
            return;
        }

        $base = \is_array($modules['*'] ?? null) ? $modules['*'] : [];
        foreach ($modules as $key => $value) {
            if (\is_string($key) && \str_contains($key, '/')) {
                $base[$key] = $value;
            }
        }

        $sets = [$base];
        if ('*' !== $this->tag && \is_array($modules[$this->tag] ?? null)) {
            $sets[] = $modules[$this->tag];
        }

        foreach ($sets as $set) {
            foreach ($set as $moduleCode => $version) {
                $moduleCode = \trim((string) $moduleCode);
                if (!\is_string($version) && !\is_int($version) && !\is_float($version)) {
                    throw new ConfigurationException("dist.php 'modules' pins '{$moduleCode}' to a " . \get_debug_type($version) . " in dist '{$this->distCode}'; a pin is a version string such as 'default', '1.4.0' or '^1.4'.");
                }
                $version = \trim((string) $version);
                if (\strlen($moduleCode) > 0 && \strlen($version) > 0) {
                    $this->requires[$moduleCode] = $version;
                }
            }
        }
    }

    /**
     * RZ-35: every package.php 'require' constraint must hold for the version of
     * the dependency this dist loads. Missing or disabled dependencies are left
     * to the L0 warning; a dependency with no semver version is not checked.
     *
     * @throws ModuleVersionException Listing every unmet constraint
     */
    private function checkRequiredVersions(): void
    {
        $conflicts = [];
        foreach ($this->registry->getModules() as $module) {
            if ($module->getStatus() === ModuleStatus::Disabled) {
                continue;
            }

            $info = $module->getModuleInfo();
            foreach ($info->getRequire() as $depCode => $constraint) {
                $dep = $this->registry->get($depCode);
                if (null === $dep || $dep->getStatus() === ModuleStatus::Disabled) {
                    continue;
                }

                $depVersion = $dep->getModuleInfo()->getVersion();
                if (!ModuleVersionResolver::satisfies($constraint, $depVersion)) {
                    $conflicts[] = "'{$info->getCode()}' {$info->getVersion()} requires '{$depCode}' {$constraint}, but this dist loads '{$depCode}' {$depVersion}";
                }
            }
        }

        if ([] !== $conflicts) {
            throw new ModuleVersionException(
                "Distributor '{$this->getIdentifier()}' has module version conflicts:\n - " . \implode("\n - ", $conflicts)
                . "\nPin a version of each dependency in dist.php 'modules' that satisfies every 'require', or update the module that requires it.",
            );
        }
    }

    /**
     * RZ-35: warn about dist.php pins that name no scanned module.
     */
    private function warnUnknownPins(): void
    {
        foreach (\array_keys($this->requires) as $code) {
            if (null === $this->registry->get($code)) {
                \trigger_error(
                    'Razy: dist.php \'modules\' pins \'' . $code . '\' in dist \'' . $this->getIdentifier() . '\', but no module folder '
                    . 'has that module code; remove the pin or restore the module.',
                    E_USER_WARNING,
                );
            }
        }
    }

    /**
     * RZ-35: claim the module version for this PHP process before its code loads.
     *
     * @throws ModuleVersionException When the process already loaded another version
     */
    private function claimVersion(Module $module): void
    {
        $info = $module->getModuleInfo();
        ModuleVersionGuard::claim($info->getCode(), $info->getVersion(), $info->getVersionFolder(), $this->getIdentifier(), $info->getPath());
    }

    /**
     * Parse cross-site data_mapping config into $this->dataMapping.
     *
     * @param array $config The distributor configuration
     */
    private function parseDataMappings(array $config): void
    {
        $config['data_mapping'] ??= [];
        if (\is_array($config['data_mapping'])) {
            foreach ($config['data_mapping'] as $path => $site) {
                if (\is_string($site)) {
                    [$domain, $dist] = \explode(':', $site . ':');
                    if (NetworkUtil::isFqdn($domain) && \preg_match('/^[a-z][\w\-]*$/i', $dist)) {
                        $this->dataMapping[$path] = [
                            'domain' => $domain,
                            'dist' => $dist,
                        ];
                    }
                }
            }
        }
    }

    /**
     * Validate and resolve module_path from config, or fall back to the distributor folder.
     *
     * @param array $config The distributor configuration
     *
     * @throws ConfigurationException
     */
    private function resolveModuleSourcePath(array $config): void
    {
        $customModulePath = $config['module_path'] ?? '';
        if (\is_string($customModulePath) && \strlen(\trim($customModulePath)) > 0) {
            $customModulePath = PathUtil::fixPath($customModulePath);
            if (!\is_dir($customModulePath)) {
                throw new ConfigurationException('The custom module_path does not exist: ' . $customModulePath);
            }

            // Validate that the path is within SYSTEM_ROOT
            $realCustomPath = \realpath($customModulePath);
            $realSystemRoot = \realpath(SYSTEM_ROOT);
            if ($realCustomPath === false || $realSystemRoot === false || !\str_starts_with($realCustomPath, $realSystemRoot)) {
                throw new ConfigurationException('The module_path must be inside the Razy project folder (SYSTEM_ROOT): ' . $customModulePath);
            }

            $this->moduleSourcePath = $customModulePath;
        } else {
            $this->moduleSourcePath = $this->folderPath;
        }
    }

    /**
     * Create ModuleRegistry, ModuleScanner, RouteDispatcher, PrerequisiteResolver
     * and register this Distributor in the DI container.
     *
     * @param bool $autoload Whether module autoloading is enabled
     */
    private function initializeSubComponents(bool $autoload): void
    {
        $this->registry = new ModuleRegistry($this, $autoload);
        $this->scanner = new ModuleScanner($this);
        $this->router = new RouteDispatcher();
        // Route `ready` gates answer through THIS predicate — one readiness
        // policy, one door (MODULE-LIFECYCLE.md L3 wires what L1 derived)
        $this->router->setReadinessProbe(
            fn (string $moduleCode): bool => $this->moduleReady($moduleCode),
        );
        $this->prerequisites = new PrerequisiteResolver($this->distCode, $this);

        if ($container = $this->getContainer()) {
            $container->instance(self::class, $this);
        }
    }

    /**
     * Start to activate the module.
     *
     * @param Module $module
     *
     * @return bool
     *
     * @throws Throwable
     */
    /**
     * Apply the dist enable-list (dossier MODULE-LIFECYCLE.md Q5):
     * `config/<dist>/modules.php` returning ['vendor/mod' => bool]. Only an
     * explicit false disables; a listed true or an unlisted module is enabled,
     * and the absent file means everything the dist lists is enabled (zero
     * behavioural change for today's sites). Codes that name no scanned module
     * warn — a dead enable-list entry is the same zombie-key class L0 killed.
     */
    private function applyEnableList(): void
    {
        $file = PathUtil::append(SYSTEM_ROOT, 'config', $this->code, 'modules.php');

        if (!\is_file($file)) {
            return; // absent = all listed enabled (the Q5 backwards-compatibility rail)
        }

        $list = (new Configuration($file))->array();

        if ($list === []) {
            return;
        }

        foreach ($this->registry->getModules() as $module) {
            $code = $module->getModuleInfo()->getCode();

            if (\array_key_exists($code, $list) && $list[$code] === false) {
                $module->disable();
            }
        }

        foreach (\array_keys($list) as $code) {
            if (\is_string($code) && $this->registry->get($code) === null) {
                \trigger_error(
                    'Razy: enable-list entry \'' . $code . '\' names no module in dist \'' . $this->code . '\' — '
                    . 'it was uninstalled, renamed, or misspelled; remove it or restore the module.',
                    E_USER_WARNING,
                );
            }
        }
    }

    private function require(Module $module): bool
    {
        if ($this->registry->isLoadable($module)) {
            if ($module->getStatus() === ModuleStatus::Pending) {
                $module->standby();
            }

            // Recursively resolve all required dependencies before initializing this module
            $requireModules = $module->getModuleInfo()->getRequire();
            foreach ($requireModules as $moduleCode => $version) {
                $reqModule = $this->registry->get($moduleCode);
                if (!$reqModule) {
                    return false;
                }

                if ($reqModule->getStatus() === ModuleStatus::Pending) {
                    if (!$this->require($reqModule)) {
                        return false;
                    }
                } elseif ($reqModule->getStatus() === ModuleStatus::Failed) {
                    return false;
                } elseif ($reqModule->getStatus() === ModuleStatus::Disabled) {
                    // A disabled dependency is not loadable this boot; the
                    // L0 pass names it so the operator connects the dots
                    // (enable it, or it was the dependents' intent that moved).
                    return false;
                }
            }

            if ($module->getStatus() === ModuleStatus::Processing) {
                $this->claimVersion($module);
                if (!$module->initialize()) {
                    $module->unload();
                    return false;
                }
                $this->registry->enqueue($module->getModuleInfo()->getCode(), $module);
            }
        }

        return ($module->getStatus() === ModuleStatus::InQueue);
    }
}
