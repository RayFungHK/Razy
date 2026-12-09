<?php
/**
 * Razy Framework — Main Entry Point.
 *
 * This is the primary bootstrap file for the Razy framework. It handles both
 * web (HTTP) and CLI execution modes. In web mode, it initialises the Application
 * object and routes the incoming request. In CLI mode, it parses command-line
 * arguments and dispatches to the appropriate terminal command script.
 *
 * Supports FrankenPHP / Caddy worker mode for persistent-process request handling.
 *
 *
 * @version 0.5
 *
 * @author  Ray Fung <hello@rayfung.hk>
 * @license MIT
 *
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Razy;

use Phar;
use Razy\Exception\DomainNotMatchedException;
use Razy\Exception\HttpException;
use Razy\Template\CompiledTemplate;
use Razy\Util\PathUtil;
use Throwable;

use const DIRECTORY_SEPARATOR;

// --- Resolve SYSTEM_ROOT: the filesystem root of the Razy installation ---
if (!\defined('SYSTEM_ROOT')) {
    // Try to use current working directory first (when phar is called from a different location)
    // Fall back to phar directory if current directory is not valid
    $pharPath = Phar::running(false); // Absolute path to the .phar archive (empty string if not running as phar)
    $currentDir = \getcwd();           // Current working directory at invocation time

    // Check if we're running from a different directory than where the phar is located
    // and if the current directory has a 'sites' subdirectory (characteristic of a Razy installation)
    // Also accept 'standalone' subdirectory for standalone/lite mode installations
    if ($pharPath && \dirname($pharPath) !== $currentDir && (
        \is_dir($currentDir . DIRECTORY_SEPARATOR . 'sites')
        || \is_dir($currentDir . DIRECTORY_SEPARATOR . 'standalone')
    )) {
        // Current working directory looks like a valid Razy installation
        \define('SYSTEM_ROOT', $currentDir);
    } else {
        // Fall back to the directory containing the phar archive
        \define('SYSTEM_ROOT', \dirname($pharPath));
        // RZ-52: remember that the working directory was NOT taken, so `build` can refuse (below)
        $razyRootFellBack = '' !== $pharPath && \realpath(\dirname($pharPath)) !== \realpath($currentDir); // realpath: C:/x vs C:\x is one folder
    }
}

// RZ-52: `build` installs into SYSTEM_ROOT. When the working directory has no sites/ and is not the
// phar's own folder, SYSTEM_ROOT fell back to the phar's folder, so `php /x/Razy.phar build .` run from
// an empty folder wrote a Razy install next to the phar. Refuse, before anything is loaded or written.
if (!empty($razyRootFellBack) && \PHP_SAPI === 'cli' && 'build' === ($_SERVER['argv'][1] ?? '')) {
    \fwrite(\STDERR, '[Error] build: the working directory (' . \getcwd() . ') has no sites/ or standalone/ folder, so Razy would install into the phar\'s folder ('
        . SYSTEM_ROOT . '). Nothing was written. Run it from the folder that holds sites/ (or standalone/), or put Razy.phar in the empty folder you want to set up and run `php Razy.phar build` there.' . \PHP_EOL);
    exit(1);
}

// PHAR_FILE: the filename of the running phar (e.g. "razy.phar")
\define('PHAR_FILE', \basename(Phar::running(false)));
// PHAR_PATH: the phar:// stream-wrapper URI used to include files from within the archive
\define('PHAR_PATH', Phar::running());

// Abort early if the resolved SYSTEM_ROOT does not point to a valid directory
if (!\is_dir(SYSTEM_ROOT)) {
    echo 'Invalid application setup directory (SYSTEM_ROOT).';

    return false;
}

// CORE_FOLDER: absolute phar:// path to the framework's core system directory
\define('CORE_FOLDER', PHAR_PATH . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR);

// Pull in the core bootstrap which registers the autoloader, reads config, and sets
// WEB_MODE / WORKER_MODE / HOSTNAME / PORT / URL_QUERY constants, among others.
require CORE_FOLDER . 'bootstrap.inc.php';

// ========================
// WEB MODE — HTTP request handling
// ========================
if (WEB_MODE) {
    // Enable or disable verbose error output based on the site configuration
    Error::configure($razyConfig);

    // RZ-14: JSON stderr logs when RAZY_LOG_FORMAT / 'log_format' says so, and
    // the X-Request-ID accept policy applied at the start of every request.
    Log\RuntimeLogging::configure($razyConfig);
    $requestIdPolicy = Http\RequestId::policyFromConfig($razyConfig);

    // Apply the configured timezone and compute the UTC offset string (e.g. "+8:00")
    if (isset($razyConfig['timezone']) && $razyConfig['timezone']) {
        try {
            \date_default_timezone_set($razyConfig['timezone']);
        } catch (\Exception $e) {
            // date_default_timezone_set emits a warning rather than throwing;
            // log the invalid value so the admin notices
            \error_log('[Razy] Invalid timezone configured: ' . $razyConfig['timezone']);
        }

        // Calculate the current UTC offset in seconds, then convert to ±H:MM format
        $utcOffset = \date('Z');                           // offset in seconds
        $minutes = \abs($utcOffset % 60);                  // remaining minutes
        $hours = \floor($utcOffset / 3600);                // whole hours
        $offset = \sprintf('%+d:%02d', $hours, $minutes);  // e.g. "+8:00"
        \define('TIMEZONE', \date_default_timezone_get());
        \define('TIMEZONE_OFFSET', $offset);
    }

    // --- Standalone Mode Detection ---
    // Standalone is the DEFAULT mode: activates when standalone/ folder exists
    // AND multisite has NOT been explicitly enabled via config or environment.
    // To switch to multisite, set 'multiple_site' => true in config.inc.php
    // or set the RAZY_MULTIPLE_SITE=true environment variable.
    $standalonePath = PathUtil::append(SYSTEM_ROOT, 'standalone');
    $isMultisiteEnabled = !empty($razyConfig['multiple_site']) || \getenv('RAZY_MULTIPLE_SITE') === 'true';
    $isStandaloneMode = \is_dir($standalonePath) && !$isMultisiteEnabled;
    \define('STANDALONE_MODE', $isStandaloneMode);

    // --- Caddy / FrankenPHP Worker Mode ---
    // In worker mode the PHP process stays alive across requests, so we wrap
    // each request in a closure passed to frankenphp_handle_request().
    if (WORKER_MODE && \function_exists('frankenphp_handle_request')) {
        // Cache RELATIVE_ROOT for per-request URL query computation
        $relativeRoot = \defined('RELATIVE_ROOT') ? RELATIVE_ROOT : '';

        // ===============================================================
        // BOOT PHASE — runs once per worker process, NOT per request.
        // Build the Application/Module/Route object graph so that incoming
        // requests only pay the cost of URL parsing + route dispatch.
        // ===============================================================
        $app = new Application();
        $firstRequestHandled = false;

        if ($isStandaloneMode) {
            $app->standalone($standalonePath);
        } else {
            // Multisite worker: the boot pass has NO request, so SERVER_NAME is
            // the bootstrap's 'UNKNOWN' sentinel — host('UNKNOWN:8080') would
            // die in matchDomain validation and frankenphp would panic the
            // whole worker pool ("too many consecutive worker failures",
            // observed 2026-09 booting the benchmark gate site). Boot the
            // default site instead: host('') resolves the '*' entry of
            // sites.inc.php, which is the documented contract for worker pods
            // (a pod serves the domain table its sites.inc.php pins; per-request
            // dispatch stays on this booted domain by Application design).
            $bootHost = ('' === HOSTNAME || 'UNKNOWN' === HOSTNAME) ? '' : HOSTNAME . ':' . PORT;
            $app->host($bootHost);
        }

        Application::Lock();

        // Build a request handler closure that will be invoked for every incoming HTTP request
        $handler = function () use ($razyConfig, $isStandaloneMode, $relativeRoot, $app, &$firstRequestHandled, $requestIdPolicy) {
            try {
                // --- Per-request state reset (prevent cross-request leaks) ---
                \header('HTTP/1.1 200', true, 200);
                \header_remove();           // Clear headers from previous request
                // RZ-10: drop the previous request's dist headers + nonce; a request
                // that never reaches a dist (unmatched 404) gets the baseline.
                Http\SecurityHeaders::setCurrent(null);
                Asset\Assets::setCurrent(null); // RZ-09: likewise the asset set
                // RZ-14: this request's id (header + log context; the previous one is gone).
                Http\RequestId::begin(null, $requestIdPolicy);
                // Note: Error::reset() is only called in the finally block below
                // to avoid redundant double-reset per request. That reset also
                // clears debug, so re-apply the config (and the per-request
                // loopback check of RAZY_DEBUG) here, or every request after
                // the first would silently run with debug off (RZ-01).
                Error::configure($razyConfig);

                // Drain any leftover output buffers from a previous request
                // that threw before flushing (e.g. ob_start in XHR/SSE).
                while (\ob_get_level() > 0) {
                    \ob_end_clean();
                }

                // RZ-18: this request's URL facts. The URL constants (HOSTNAME,
                // SITE_URL_ROOT, RAZY_URL_ROOT, URL_QUERY, ...) were defined once at
                // the worker's boot, before any real request; $_SERVER is refreshed
                // per request by FrankenPHP, so rebuild from it. getSiteURL(), XHR
                // and the router read RequestUrl::current().
                $requestUrl = Http\RequestUrl::fromServer($_SERVER, $relativeRoot);
                Http\RequestUrl::setCurrent($requestUrl);
                $urlQuery = $requestUrl->urlQuery();

                // Framework liveness probe — answered pre-dispatch, zero module context.
                // (below the relative root, but KEEP the query string for ?token=)
                $probeQuery = $requestUrl->fullUrlQuery();
                if (Health::respondIfRequested($probeQuery)) {
                    return;
                }

                // Prometheus scrape endpoint (HPA metric source) — same pre-dispatch tier.
                if (Metrics::respondIfRequested($probeQuery)) {
                    return;
                }

                // Business request accounting; probes/scrapes above return early and are
                // deliberately NOT counted (scrape-driven autoscaling must not self-feed).
                // RZ-13: readiness probes are answered by the dist, but they are
                // probes too: keep them out of the request counter.
                if (!Health::isReadyProbe($urlQuery)) {
                    Metrics::recordRequest();
                }

                if (!$firstRequestHandled) {
                    // ── First request: full module lifecycle ──────────────
                    // Run the complete init chain (Module::initialize → __onInit
                    // → prepare → validate → matchRoute) so that routes, middleware,
                    // and lifecycle hooks are all wired up.
                    try {
                        if ($isStandaloneMode) {
                            if (!$app->queryStandalone($urlQuery)) {
                                Error::show404();
                            }
                        } else {
                            if (!$app->query($urlQuery)) {
                                Error::show404();
                            }
                        }
                    } finally {
                        // An XHR answer, a redirect and a 404 leave by exception: the boot is done all
                        // the same. A standalone app whose boot failed boots again on the next request;
                        // the multisite dispatch() builds its own distributor and needs nothing from here.
                        $firstRequestHandled = !$isStandaloneMode || true === $app->getStandaloneDistributor()?->isCoreInitialized();
                    }
                } else {
                    // ── Subsequent requests: lightweight fast dispatch ────
                    // The object graph (Application → Standalone → Module →
                    // RouteDispatcher) persists from the boot phase. No module
                    // re-init, no route re-registration, no session_start(),
                    // no gc_collect_cycles() — just URL match and execute.
                    //
                    // Multisite: Domain::dispatchQuery() caches Distributors
                    // keyed by distCode@tag, with periodic config fingerprint
                    // checks for hot-reload when dist.php or modules change.
                    if ($isStandaloneMode) {
                        if (!$app->dispatchStandalone($urlQuery)) {
                            Error::show404();
                        }
                    } else {
                        if (!$app->dispatch($urlQuery)) {
                            Error::show404();
                        }
                    }
                }
            } catch (HttpException $e) {
                // HTTP-level exceptions (404, redirect, XHR response sent) —
                // response was already sent, request ends gracefully.
            } catch (Throwable $e) {
                // Attempt to render a friendly error page; fall back to generic message
                try {
                    Error::showException($e);
                } catch (Throwable $inner) {
                    \error_log('[Razy] Uncaught exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                    echo 'An internal error occurred. Please check the error log.';
                }
            } finally {
                // --- Per-request cleanup ---
                // Reset error state and close any session that user code may
                // have opened (prevents session file-lock deadlocks).
                Error::reset();
                Http\RequestId::reset();
                if (\session_status() === PHP_SESSION_ACTIVE) {
                    \session_write_close();
                }
                // RZ-18: no URL state between requests.
                Http\RequestUrl::setCurrent(null);
            }
        };

        // Hand the closure to FrankenPHP which will call it for each HTTP request.
        // Loop until the worker is told to stop (frankenphp_handle_request returns false).
        // Each iteration blocks until a new request arrives, calls $handler with the
        // superglobals populated, and then returns true to keep the loop alive.
        $maxRequests = (int) (\getenv('WORKER_MAX_REQUESTS') ?: 0);  // 0 = unlimited
        $requestCount = 0;
        $gcInterval = (int) (\getenv('WORKER_GC_INTERVAL') ?: 500); // GC every N requests
        do {
            $running = \frankenphp_handle_request($handler);
            ++$requestCount;
            // Periodic GC instead of per-request — avoids the ~5% overhead of
            // gc_collect_cycles() on every single request.
            if ($gcInterval > 0 && $requestCount % $gcInterval === 0) {
                \gc_collect_cycles();
                CompiledTemplate::clearCache(); // Prevent unbounded template cache growth
            }
        } while ($running && ($maxRequests <= 0 || $requestCount < $maxRequests));
    } else {
        // --- Standard (non-worker) request handling ---
        try {
            // RZ-14: this request's id (X-Request-ID response header + log context).
            Http\RequestId::begin(null, $requestIdPolicy);

            // Framework liveness probe — answered before any Application boot (§ checklist).
            $probeRaw = (string) ($_SERVER['REQUEST_URI'] ?? '');
            if (\defined('RELATIVE_ROOT') && RELATIVE_ROOT !== '') {
                $probeRaw = (string) \preg_replace('#^' . \preg_quote(RELATIVE_ROOT, '#') . '#', '', $probeRaw);
            }
            if (Health::respondIfRequested($probeRaw)) {
                return true;
            }
            if (Metrics::respondIfRequested($probeRaw)) {
                return true;
            }
            if (!Health::isReadyProbe($probeRaw)) { // RZ-13: probes are not business traffic
                Metrics::recordRequest();
            }

            $app = new Application();

            if ($isStandaloneMode) {
                // Standalone mode: bypass Domain/multisite, load single module
                $app->standalone($standalonePath);
            } else {
                // Normal multisite mode: resolve domain and match distributor.
                // RZ-56: a host not in sites.inc.php is a plain 404, not a 500 page.
                try {
                    $app->host(HOSTNAME . ':' . PORT);
                } catch (DomainNotMatchedException) {
                    Error::show404();
                }
            }

            Application::Lock();

            // Schedule post-request validation on shutdown
            \register_shutdown_function(function () use ($app) {
                $app->validation();
            });

            // Attempt to route the request; show 404 if no matching route is found
            if ($isStandaloneMode) {
                if (!$app->queryStandalone(URL_QUERY)) {
                    Error::show404();
                }
            } else {
                if (!$app->query(URL_QUERY)) {
                    Error::show404();
                }
            }

            // Clean up application resources
            $app->dispose();
        } catch (HttpException $e) {
            // HTTP-level exceptions (404, redirect, XHR response sent) —
            // response was already sent, request ends gracefully.
        } catch (Throwable $e) {
            // Render exception page; if that also fails, log and output generic message
            try {
                Error::showException($e);
            } catch (Throwable $inner) {
                \error_log('[Razy] Uncaught exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
                echo 'An internal error occurred. Please check the error log.';
            }
        }
    }
} else {
    // ========================
    // CLI MODE — Terminal command dispatch
    // ========================
    $argv = $_SERVER['argv']; // Raw argument list from the command line
    \array_shift($argv);       // Remove the script name (first element)

    if (!empty($argv)) {
        // The first remaining argument is the command name (e.g. "build", "serve")
        $command = \array_shift($argv);

        // Validate CLI command name — only allow alphanumeric, dash, underscore
        if (!\preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $command)) {
            echo Terminal::COLOR_RED . '[Error] Invalid command name.' . Terminal::COLOR_DEFAULT . PHP_EOL;
            exit(1);
        }

        $parameters = [];  // Parsed named parameters (flags and key-value pairs)
        // -f <path>: override the default framework system path
        $systemPath = './';
        foreach ($argv as $index => $arg) {
            // Handle the "-f" flag which specifies an alternative Razy system directory
            if ('-f' === $arg) {
                $systemPath = $argv[$index + 1] ?? '';
                if (!$systemPath || !\is_dir($systemPath)) {
                    echo Terminal::COLOR_RED . '[Error] The location is not a valid directory.' . Terminal::COLOR_DEFAULT . PHP_EOL;

                    exit(1);
                }
                // Remove -f and its associated value so they are not passed to the command
                unset($argv[$index], $argv[$index + 1]);
            } elseif (\strlen($arg) > 0 && '-' === $arg[0]) {
                // Any argument starting with "-" is treated as a named parameter
                $name = \substr($arg, 1); // Strip the leading dash

                // Determine parameter value: -p and -debug consume the next arg;
                // all other flags are simple booleans.
                $value = match ($name) {
                    'p', 'debug' => $argv[$index + 1] ?? '',
                    default => true,
                };

                // -p is accumulative (may appear multiple times), store as an array
                if ('p' === $name) {
                    if (!isset($parameters[$name]) || !\is_array($parameters[$name])) {
                        $parameters[$name] = [];
                    }
                    $parameters[$name][] = $value;
                } else {
                    $parameters[$name] = $value;
                }
            }
        }

        // Resolve the system path to an absolute path for consistent file operations
        \define('RAZY_PATH', \realpath($systemPath));

        // Build the path to the command's handler script inside the phar
        // e.g. phar://razy.phar/system/terminal/build.inc.php
        $closureFilePath = PathUtil::append(PHAR_PATH, 'system/terminal/', $command . '.inc.php');
        if (\is_file($closureFilePath)) {
            try {
                // Each command script returns a Closure; include it and execute via Terminal
                $closure = include $closureFilePath;

                // Some terminal/*.inc.php files are shared helper libraries (e.g.,
                // publish.inc.php, required at runtime by pkg.inc.php) and return
                // nothing. Dispatching them would crash Terminal::run() with a
                // TypeError — fail with an actionable message instead.
                if (!$closure instanceof \Closure) {
                    $hint = $command === 'publish'
                        ? " The standalone 'publish' command was merged into 'pkg publish' — run: php Razy.phar pkg publish"
                        : '';
                    echo Terminal::COLOR_RED . "[Error] Command '" . $command . "' is not available." . $hint . Terminal::COLOR_DEFAULT . PHP_EOL;

                    exit(1);
                }

                (new Terminal($command))->run($closure, $argv, $parameters);
            } catch (Throwable $e) {
                // Print the error in red to stderr and exit non-zero
                Error\ErrorRenderer::writeCli(PHP_EOL . Terminal::COLOR_RED . $e->getMessage() . Terminal::COLOR_DEFAULT . PHP_EOL);
                exit(1);
            }

            return true;
        }

        // Unknown command — notify the user
        echo Terminal::COLOR_RED . '[Error] Command ' . $command . ' is not available.' . Terminal::COLOR_DEFAULT . PHP_EOL;
        exit(1);
    }
}
// __HALT_COMPILER() marks the end of PHP code and the start of the phar stub data.
// Everything after this line is binary archive content managed by the Phar extension.
__HALT_COMPILER();
