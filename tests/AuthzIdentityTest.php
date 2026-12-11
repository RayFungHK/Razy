<?php

/**
 * This file is part of Razy.
 *
 * RZ-06: request-scoped principal, 401 (sign in) vs 403 (refused), and a
 * pluggable denial renderer. The default pages no longer name module or
 * route internals.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Razy\Application;
use Razy\Asset\Assets;
use Razy\Authz\Denial;
use Razy\Authz\Gate;
use Razy\Authz\Identity;
use Razy\Authz\Middleware;
use Razy\Authz\Principal;
use Razy\Authz\Refusal;
use Razy\Distributor;
use Razy\Distributor\RouteDispatcher;
use Razy\Domain;
use Razy\Exception\ConfigurationException;
use Razy\Http\Headers;
use Razy\Http\SecurityHeaders;
use Razy\RuntimeMode;
use Razy\Rzx\Host as RzxHost;
use Razy\Util\PathUtil;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

#[CoversClass(Identity::class)]
#[CoversClass(Principal::class)]
#[CoversClass(Refusal::class)]
#[CoversClass(Middleware::class)]
#[CoversClass(Denial::class)]
class AuthzIdentityTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
    }

    // ── Principal / Identity ──────────────────────────────────

    public function testPrincipalCarriesIdAndAttributes(): void
    {
        $p = new Principal('42', ['tenant' => 't1', 'roles' => ['admin']]);
        $this->assertSame('42', $p->id);
        $this->assertSame('t1', $p->get('tenant'));
        $this->assertSame('fallback', $p->get('missing', 'fallback'));
    }

    public function testIdentityResolvesOncePerRequest(): void
    {
        $calls = 0;
        $identity = new Identity();
        $identity->setResolver(function (array $context) use (&$calls): ?Principal {
            $calls++;

            return new Principal('u1');
        }, 'vendor/auth');

        $this->assertSame('u1', $identity->principal()?->id);
        $this->assertSame('u1', $identity->principal()?->id);
        $this->assertSame(1, $calls, 'one lookup per request');

        $identity->reset();
        $identity->principal();
        $this->assertSame(2, $calls, 'a new request resolves again');
    }

    public function testANewRequestNeverSeesTheLastPrincipalEvenBeforeTheMiddleware(): void
    {
        // Worker mode: __onEntry, unmatched routes and 404 handlers run before
        // (or without) the Authz middleware's reset().
        $who = 'alice';
        $identity = new Identity();
        $identity->setResolver(static function () use (&$who): Principal {
            return new Principal($who);
        }, 'vendor/auth');
        $previous = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;

        try {
            $_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
            $this->assertSame('alice', $identity->principal()?->id);
            $who = 'bob';
            $_SERVER['REQUEST_TIME_FLOAT'] = 1001.0;
            $this->assertSame('bob', $identity->principal()?->id);
        } finally {
            $_SERVER['REQUEST_TIME_FLOAT'] = $previous;
        }
    }

    public function testNullPrincipalIsAlsoCached(): void
    {
        $calls = 0;
        $identity = new Identity();
        $identity->setResolver(function () use (&$calls): ?Principal {
            $calls++;

            return null;
        }, 'vendor/auth');
        $this->assertNull($identity->principal());
        $this->assertNull($identity->principal());
        $this->assertFalse($identity->isUnavailable());
        $this->assertSame(1, $calls);
    }

    #[TestWith([false, 'RuntimeException'])]
    #[TestWith([true, 'RuntimeException@anonymous'])]
    public function testThrowingResolverCachesOutageAndLogsRedactedDiagnostics(bool $anonymous, string $exceptionClass): void
    {
        $message = 'postgresql://secret-user:super-secret-pass@10.0.0.1/prod';
        $error = $anonymous ? new class($message) extends RuntimeException {} : new RuntimeException($message);
        $identity = new Identity();
        $identity->setResolver(static fn (): ?Principal => throw $error, 'vendor/auth');
        $log = \tempnam(\sys_get_temp_dir(), 'razy_authz_log');
        $this->assertNotFalse($log);
        $previous = \ini_set('error_log', $log);

        try {
            $module = $this->createMock(\Razy\Module::class);
            $module->method('getAuthzIdentity')->willReturn($identity);
            $controller = new class($module) extends \Razy\Controller {};

            $this->assertFalse($identity->isUnavailable());
            $this->assertNull($controller->principal());
            $this->assertTrue($identity->isUnavailable());
            $this->assertNull($identity->principal());
            $this->assertTrue($identity->isUnavailable());
            $identity->reset();
            $this->assertFalse($identity->isUnavailable());

            $logged = (string) \file_get_contents($log);
            $diagnostic = '[Razy] identity resolver failed (vendor/auth): ' . $exceptionClass
                . ' at ' . \basename($error->getFile()) . ':' . $error->getLine();
            $this->assertMatchesRegularExpression('/^\[[^\r\n]+\] ' . \preg_quote($diagnostic, '/') . '\R$/D', $logged);
            foreach (['super-secret-pass', 'secret-user', '10.0.0.1'] as $secret) {
                $this->assertStringNotContainsString($secret, $logged);
            }
        } finally {
            \ini_set('error_log', (string) $previous);
            \unlink($log);
        }
    }

    public function testWorkerRequestClearsOutageWithoutCallingResolver(): void
    {
        $calls = 0;
        $identity = new Identity();
        $identity->setResolver(static function () use (&$calls): ?Principal {
            if (++$calls === 1) {
                throw new RuntimeException('resolver unavailable');
            }

            return null;
        }, 'vendor/auth');
        $server = $_SERVER;

        try {
            $_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
            $this->assertNull($identity->principal());
            $this->assertTrue($identity->isUnavailable());

            $_SERVER['REQUEST_TIME_FLOAT'] = 1001.0;
            $this->assertFalse($identity->isUnavailable());
            $this->assertSame(1, $calls);
            $this->assertNull($identity->principal());
            $this->assertFalse($identity->isUnavailable());
            $this->assertSame(2, $calls);
        } finally {
            $_SERVER = $server;
        }
    }

    public function testSubMicrosecondFloatMarkersClearPrincipalAndOutageWithoutTruncation(): void
    {
        $calls = 0;
        $identity = new Identity();
        $identity->setResolver(static function () use (&$calls): ?Principal {
            return match (++$calls) {
                1 => new Principal('alice'),
                2 => throw new RuntimeException('resolver unavailable'),
                default => new Principal('bob'),
            };
        }, 'vendor/auth');
        $server = $_SERVER;

        try {
            // Both floats stringify to "1796990000" at PHP's default precision=14.
            $_SERVER['REQUEST_TIME_FLOAT'] = 1796990000.000001;
            $this->assertSame('alice', $identity->principal()?->id);

            $_SERVER['REQUEST_TIME_FLOAT'] = 1796990000.000002;
            $this->assertNull($identity->principal());
            $this->assertTrue($identity->isUnavailable());

            $_SERVER['REQUEST_TIME_FLOAT'] = 1796990000.000003;
            $this->assertFalse($identity->isUnavailable());
            $this->assertSame(2, $calls);
            $this->assertSame('bob', $identity->principal()?->id);
            $this->assertFalse($identity->isUnavailable());
            $this->assertSame(3, $calls);
        } finally {
            $_SERVER = $server;
        }
    }

    public function testOnlyOneModuleOwnsTheResolver(): void
    {
        $identity = new Identity();
        $identity->setResolver(static fn (): ?Principal => null, 'vendor/auth');
        $identity->setResolver(static fn (): ?Principal => null, 'vendor/auth');
        $this->expectException(LogicException::class);
        $identity->setResolver(static fn (): ?Principal => null, 'vendor/other');
    }

    public function testNoResolverMeansNoPrincipal(): void
    {
        $identity = new Identity();
        $this->assertFalse($identity->hasResolver());
        $this->assertNull($identity->principal());
    }

    // ── Middleware ────────────────────────────────────────────

    public function testSignedOutOnAnAbilityRouteIs401NotTheAbility(): void
    {
        $gate = new Gate();
        $asked = false;
        $gate->define('chat.use', function () use (&$asked): bool {
            $asked = true;

            return true;
        });
        $identity = $this->identity(null);
        $mw = new Middleware($gate, $this->recording($seen), $identity);

        $this->assertNull($mw->handle(['authz' => 'chat.use'], fn () => 'ran'));
        $this->assertTrue($seen['unauthenticated']);
        $this->assertFalse($asked, 'the ability is never asked about a signed-out request');
    }

    public function testSignedInButRefusedIs403(): void
    {
        $gate = new Gate();
        $gate->define('admin.panel', static fn (array $c): bool => ($c['principal']?->get('role')) === 'admin');
        $mw = new Middleware($gate, $this->recording($seen), $this->identity(new Principal('7', ['role' => 'user'])));

        $mw->handle(['authz' => 'admin.panel'], fn () => 'ran');
        $this->assertFalse($seen['unauthenticated']);
        $this->assertFalse($seen['undefined']);
    }

    public function testMiddlewareRefusesOutageAndRecoversOnTheNextRequest(): void
    {
        $available = false;
        $asked = false;
        $identity = new Identity();
        $identity->setResolver(static function () use (&$available): Principal {
            if (!$available) {
                throw new RuntimeException('resolver unavailable');
            }

            return new Principal('u1');
        }, 'vendor/auth');
        $gate = new Gate();
        $gate->define('chat.use', static function (array $context) use (&$asked): bool {
            $asked = true;

            return $context['principal']->id === 'u1';
        });
        $middleware = new Middleware($gate, $this->recording($seen), $identity);
        $context = ['authz' => 'chat.use'];

        $this->assertNull($middleware->handle($context, fn () => 'ran'));
        $this->assertSame(['ability' => 'chat.use', 'undefined' => false, 'unauthenticated' => false, 'unavailable' => true], $seen);
        $this->assertFalse($asked);

        $available = true;
        $seen = null;
        $this->assertSame('ran', $middleware->handle($context, fn () => 'ran'));
        $this->assertTrue($asked);
        $this->assertFalse($identity->isUnavailable());
        $this->assertNull($seen);
    }

    public function testAbilityPredicatesReceiveThePrincipal(): void
    {
        $gate = new Gate();
        $gate->define('admin.panel', static fn (array $c): bool => ($c['principal']?->get('role')) === 'admin');
        $mw = new Middleware($gate, $this->recording($seen), $this->identity(new Principal('1', ['role' => 'admin'])));

        $this->assertSame('ran', $mw->handle(['authz' => 'admin.panel'], fn (array $c) => $c['principal']->id === '1' ? 'ran' : 'no'));
        $this->assertNull($seen);
    }

    public function testWithoutAResolverTheOldBehaviourStands(): void
    {
        $gate = new Gate();
        $gate->define('x', static fn (): bool => false);
        $mw = new Middleware($gate, $this->recording($seen), new Identity());

        $mw->handle(['authz' => 'x'], fn () => 'ran');
        $this->assertFalse($seen['unauthenticated'], 'no resolver = no notion of signed out: 403');
    }

    public function testMiddlewareStartsEachRequestWithAFreshPrincipal(): void
    {
        $who = 'alice';
        $identity = new Identity();
        $identity->setResolver(static function () use (&$who): Principal {
            return new Principal($who);
        }, 'vendor/auth');
        $mw = new Middleware(new Gate(), $this->recording($seen), $identity);

        $mw->handle([], fn () => $identity->principal());
        $who = 'bob';
        $this->assertSame('bob', $mw->handle([], fn () => $identity->principal()?->id), 'worker mode: request 2 never sees request 1');
    }

    public function testMiddlewareRefusalPathsOverwritePrepopulatedDenialFlagsAndKeepOtherContext(): void
    {
        $gate = new Gate();
        $gate->define('admin.panel', static fn (): bool => false);
        $captured = null;
        $capture = static function (array $context, string $ability, bool $undefined = false) use (&$captured): null {
            $captured = [
                'ability' => $ability,
                'undefined' => $undefined,
                'unauthenticated' => $context['unauthenticated'] ?? null,
                'unavailable' => $context['unavailable'] ?? null,
                'custom' => $context['custom'] ?? null,
            ];

            return null;
        };

        // 1. Outage overwrites incoming unavailable=false and unauthenticated=true.
        $outageIdentity = new Identity();
        $outageIdentity->setResolver(static fn (): ?Principal => throw new RuntimeException('db down'), 'vendor/auth');
        $outageMw = new Middleware($gate, $capture, $outageIdentity);
        $outageMw->handle(
            ['authz' => 'admin.panel', 'unavailable' => false, 'unauthenticated' => true, 'custom' => 'keep'],
            static fn (): string => 'ran',
        );
        $this->assertSame([
            'ability' => 'admin.panel',
            'undefined' => false,
            'unauthenticated' => false,
            'unavailable' => true,
            'custom' => 'keep',
        ], $captured);

        // 2. Signed out overwrites incoming unavailable=true.
        $signedOutMw = new Middleware($gate, $capture, $this->identity(null));
        $signedOutMw->handle(
            ['authz' => 'admin.panel', 'unavailable' => true, 'unauthenticated' => false, 'custom' => 'keep'],
            static fn (): string => 'ran',
        );
        $this->assertSame([
            'ability' => 'admin.panel',
            'undefined' => false,
            'unauthenticated' => true,
            'unavailable' => false,
            'custom' => 'keep',
        ], $captured);

        // 3. Defined-but-denied ability overwrites incoming unavailable=true and unauthenticated=true.
        $deniedMw = new Middleware($gate, $capture, $this->identity(new Principal('7')));
        $deniedMw->handle(
            ['authz' => 'admin.panel', 'unavailable' => true, 'unauthenticated' => true, 'custom' => 'keep'],
            static fn (): string => 'ran',
        );
        $this->assertSame([
            'ability' => 'admin.panel',
            'undefined' => false,
            'unauthenticated' => false,
            'unavailable' => false,
            'custom' => 'keep',
        ], $captured);

        // 4. Undefined ability overwrites incoming unavailable=true and unauthenticated=true.
        $deniedMw->handle(
            ['authz' => 'missing.ability', 'unavailable' => true, 'unauthenticated' => true, 'custom' => 'keep'],
            static fn (): string => 'ran',
        );
        $this->assertSame([
            'ability' => 'missing.ability',
            'undefined' => true,
            'unauthenticated' => false,
            'unavailable' => false,
            'custom' => 'keep',
        ], $captured);
    }

    public function testDistributorEntryHookOutageIsPreservedAndWorkerRequestsIsolateAcrossCollidingAndAbsentMarkers(): void
    {
        $distCode = 'rz_authz_503_' . \bin2hex(\random_bytes(4));
        $distPath = PathUtil::append(SITES_FOLDER, $distCode);
        $controller = PathUtil::append($distPath, 'acme', 'authprobe', 'default', 'controller');
        \mkdir($controller, 0o777, true);
        \file_put_contents($distPath . '/dist.php', "<?php\nreturn ['dist' => '{$distCode}'];\n");
        \file_put_contents($distPath . '/acme/authprobe/module.php', "<?php\nreturn ['module_code' => 'acme/authprobe', 'author' => 't', 'description' => 't'];\n");
        \file_put_contents($distPath . '/acme/authprobe/default/package.php', "<?php\nreturn ['alias' => 'authprobe'];\n");
        \file_put_contents($controller . '/authprobe.php', <<<'PHP'
            <?php
            use Razy\Authz\Principal;
            use Razy\Controller;
            use Razy\Http\RequestContext;
            use Razy\Http\Response;
            use Razy\Route;
            return new class(null) extends Controller {
                public function __onInit($agent): bool
                {
                    $agent->addRoute('/secret', (new Route('secret'))->can('secret.view'));
                    return true;
                }
                public function __onLoad($agent): bool
                {
                    $agent->identity(function (): ?Principal {
                        $state = &$GLOBALS['rz_authz_503_probe'];
                        $state['resolver_calls']++;
                        if ($state['outcome'] === 'throw') {
                            throw new RuntimeException('db-dsn-secret-down');
                        }
                        return new Principal($state['outcome']);
                    });
                    $agent->addAuthzAbility('secret.view', function (array $ctx): bool {
                        $GLOBALS['rz_authz_503_probe']['ability_calls']++;
                        return ($ctx['principal'] ?? null) instanceof Principal;
                    });
                    $agent->resolveRequest(function (RequestContext $request): ?Response {
                        $state = &$GLOBALS['rz_authz_503_probe'];
                        $state['early_unavailable'][] = $state['identity']->isUnavailable();
                        if ($request->path === '/early-stop/') {
                            $this->principal();
                            return Response::notFound();
                        }
                        return null;
                    });
                    return true;
                }
                public function __onEntry(array $routedInfo): void
                {
                    $GLOBALS['rz_authz_503_probe']['entry_principals'][] = $this->principal()?->id;
                }
            };
            PHP);
        \file_put_contents($controller . '/authprobe.secret.php', <<<'PHP'
            <?php
            return function (): void {
                $GLOBALS['rz_authz_503_probe']['route_calls']++;
                echo 'ok:' . ($this->principal()?->id ?? 'none');
            };
            PHP);

        $GLOBALS['rz_authz_503_probe'] = [
            'resolver_calls' => 0,
            'ability_calls' => 0,
            'route_calls' => 0,
            'early_unavailable' => [],
            'entry_principals' => [],
        ];

        $server = $_SERVER;
        $hadSession = isset($_SESSION);
        $session = $_SESSION ?? null;
        $log = \tempnam(\sys_get_temp_dir(), 'razy_authz_dist_log');
        $this->assertNotFalse($log);
        $previousLog = \ini_set('error_log', $log);

        try {
            RuntimeMode::simulateWeb(true);
            $_SERVER['HTTP_HOST'] = 'example.test';
            $_SERVER['SERVER_NAME'] = 'example.test';
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['HTTP_ACCEPT'] = 'application/json';
            unset($_SERVER['HTTP_X_REQUESTED_WITH']);

            $domain = $this->createStub(Domain::class);
            $domain->method('getDomainName')->willReturn('example.test');
            $dist = new Distributor($distCode, '*', $domain, '/', '/secret/');
            $GLOBALS['rz_authz_503_probe']['identity'] = $dist->getAuthzIdentity();
            $dist->initialize();

            $urlQueryProp = new ReflectionProperty(Distributor::class, 'urlQuery');
            $run = static function (string $path, ?float $timeFloat, string $outcome) use ($dist, $urlQueryProp): array {
                if ($timeFloat === null) {
                    unset($_SERVER['REQUEST_TIME_FLOAT']);
                } else {
                    $_SERVER['REQUEST_TIME_FLOAT'] = $timeFloat;
                }
                $GLOBALS['rz_authz_503_probe']['outcome'] = $outcome;
                $_SERVER['REQUEST_URI'] = $path;
                $urlQueryProp->setValue($dist, $path);
                Headers::startCapture();
                \ob_start();
                try {
                    $dist->matchRoute();
                } finally {
                    $body = (string) \ob_get_clean();
                    $captured = Headers::stopCapture();
                }

                return ['status' => $captured['status'], 'headers' => $captured['headers'], 'body' => $body];
            };

            // Req 1: __onEntry fails; Middleware preserves outage (single resolver call, single log, 503).
            $r1 = $run('/secret/', 1796990000.000001, 'throw');
            $this->assertSame(503, $r1['status']);
            $this->assertSame(1, $GLOBALS['rz_authz_503_probe']['resolver_calls']);
            $this->assertSame(0, $GLOBALS['rz_authz_503_probe']['ability_calls']);
            $this->assertSame(0, $GLOBALS['rz_authz_503_probe']['route_calls']);
            $this->assertSame([false], $GLOBALS['rz_authz_503_probe']['early_unavailable']);
            $this->assertSame([null], $GLOBALS['rz_authz_503_probe']['entry_principals']);

            // Req 2: colliding float at precision=14 starts fresh and succeeds with u1.
            $r2 = $run('/secret/', 1796990000.000002, 'u1');
            $this->assertSame('ok:u1', $r2['body']);
            $this->assertSame(3, $GLOBALS['rz_authz_503_probe']['resolver_calls']);
            $this->assertSame(1, $GLOBALS['rz_authz_503_probe']['ability_calls']);
            $this->assertSame(1, $GLOBALS['rz_authz_503_probe']['route_calls']);

            // Req 3: identical float marker still resets at request start and returns 503.
            $r3 = $run('/secret/', 1796990000.000002, 'throw');
            $this->assertSame(503, $r3['status']);
            $this->assertSame(4, $GLOBALS['rz_authz_503_probe']['resolver_calls']);
            $this->assertSame(1, $GLOBALS['rz_authz_503_probe']['ability_calls']);
            $this->assertSame(1, $GLOBALS['rz_authz_503_probe']['route_calls']);

            // Req 4: absent marker recovers with u2.
            $r4 = $run('/secret/', null, 'u2');
            $this->assertSame('ok:u2', $r4['body']);
            $this->assertSame(6, $GLOBALS['rz_authz_503_probe']['resolver_calls']);

            // Req 5: consecutive absent marker does NOT inherit u2.
            $r5 = $run('/secret/', null, 'u3');
            $this->assertSame('ok:u3', $r5['body']);
            $this->assertSame(8, $GLOBALS['rz_authz_503_probe']['resolver_calls']);

            // Req 6: early request resolver triggers outage and ends request before middleware.
            $r6 = $run('/early-stop/', null, 'throw');
            $this->assertSame(404, $r6['status']);
            $this->assertSame(9, $GLOBALS['rz_authz_503_probe']['resolver_calls']);

            // Req 7: consecutive absent marker starts clean even after non-middleware outage.
            $r7 = $run('/secret/', null, 'u4');
            $this->assertSame('ok:u4', $r7['body']);
            $this->assertSame(11, $GLOBALS['rz_authz_503_probe']['resolver_calls']);
            $this->assertSame([false, false, false, false, false, false, false], $GLOBALS['rz_authz_503_probe']['early_unavailable']);
            $this->assertSame([null, 'u1', null, 'u2', 'u3', 'u4'], $GLOBALS['rz_authz_503_probe']['entry_principals']);

            // Exactly 3 outage log lines (Req 1, Req 3, Req 6), zero secret text.
            $lines = \array_values(\array_filter(\preg_split('/\R/', (string) \file_get_contents($log)) ?: []));
            $this->assertCount(3, $lines);
            $this->assertStringNotContainsString('db-dsn-secret-down', \implode("\n", $lines));

            // Also prove Distributor::dispatch() in real WORKER_MODE=true isolates consecutive requests.
            $script = \tempnam(\sys_get_temp_dir(), 'razy_worker_authz_');
            $this->assertNotFalse($script);
            $workerLog = \tempnam(\sys_get_temp_dir(), 'razy_worker_authz_log_');
            $this->assertNotFalse($workerLog);
            try {
                \file_put_contents($script, \sprintf(<<<'PHP'
                    <?php
                    declare(strict_types=1);
                    define('SYSTEM_ROOT', %s);
                    define('PHAR_PATH', SYSTEM_ROOT . '/src');
                    define('SITES_FOLDER', %s);
                    define('CLI_MODE', false);
                    define('WEB_MODE', true);
                    define('WORKER_MODE', true);
                    define('SITE_URL_ROOT', 'http://localhost');
                    define('HOSTNAME', 'example.test');
                    define('SHARED_FOLDER', SYSTEM_ROOT . '/shared');
                    define('DATA_FOLDER', SYSTEM_ROOT . '/data');
                    define('PHAR_FILE', '');
                    ini_set('error_log', %s);
                    require SYSTEM_ROOT . '/tests/test_functions.php';
                    spl_autoload_register(static function (string $class): void {
                        $prefix = 'Razy\\';
                        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
                            return;
                        }
                        $file = SYSTEM_ROOT . '/src/library/Razy/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                        if (is_file($file)) {
                            require $file;
                        }
                    });
                    use Razy\Application;
                    use Razy\Authz\Identity;
                    use Razy\Distributor;
                    use Razy\Domain;
                    use Razy\Http\Headers;
                    $_SERVER['HTTP_HOST'] = 'example.test';
                    $_SERVER['SERVER_NAME'] = 'example.test';
                    $_SERVER['REQUEST_METHOD'] = 'GET';
                    $_SERVER['HTTP_ACCEPT'] = 'application/json';
                    unset($_SERVER['HTTP_X_REQUESTED_WITH']);
                    $GLOBALS['rz_authz_503_probe'] = [
                        'resolver_calls' => 0,
                        'ability_calls' => 0,
                        'route_calls' => 0,
                        'early_unavailable' => [],
                        'entry_principals' => [],
                        'outcome' => 'boot',
                    ];
                    $domain = (new ReflectionClass(Domain::class))->newInstanceWithoutConstructor();
                    (new ReflectionProperty(Domain::class, 'app'))->setValue($domain, new Application());
                    (new ReflectionProperty(Domain::class, 'domain'))->setValue($domain, 'example.test');
                    $dist = new Distributor(%s, '*', $domain, '/', '/secret/');
                    $GLOBALS['rz_authz_503_probe']['identity'] = $dist->getAuthzIdentity();
                    $dist->initialize();
                    Headers::startCapture();
                    ob_start();
                    $dist->matchRoute();
                    ob_end_clean();
                    Headers::stopCapture();
                    $resolved = new ReflectionProperty(Identity::class, 'resolved');
                    $run = static function (string $path, ?float $timeFloat, string $outcome) use ($dist, $resolved): array {
                        if ($timeFloat === null) {
                            unset($_SERVER['REQUEST_TIME_FLOAT']);
                        } else {
                            $_SERVER['REQUEST_TIME_FLOAT'] = $timeFloat;
                        }
                        $_SERVER['REQUEST_URI'] = $path;
                        $state = &$GLOBALS['rz_authz_503_probe'];
                        $state['outcome'] = $outcome;
                        $callsBefore = $state['resolver_calls'];
                        Headers::startCapture();
                        ob_start();
                        try {
                            $dist->dispatch($path);
                            // Observe the cache before the next request can clear it.
                            $identity = $dist->getAuthzIdentity();
                            $unavailableOnExit = $identity->isUnavailable();
                            $resolvedOnExit = $resolved->getValue($identity);
                        } finally {
                            $body = (string) ob_get_clean();
                            $captured = Headers::stopCapture();
                        }
                        return [
                            'status' => $captured['status'],
                            'body' => $body,
                            'unavailable_on_exit' => $unavailableOnExit,
                            'resolved_on_exit' => $resolvedOnExit,
                            'resolver_calls' => $state['resolver_calls'] - $callsBefore,
                        ];
                    };
                    $results = [
                        $run('/secret/', 1796990000.000001, 'throw'),
                        $run('/secret/', 1796990000.000002, 'w1'),
                        $run('/secret/', 1796990000.000002, 'throw'),
                        $run('/secret/', null, 'w2'),
                        $run('/secret/', null, 'w3'),
                        $run('/early-stop/', null, 'throw'),
                        $run('/secret/', null, 'w4'),
                    ];
                    echo json_encode([
                        'results' => $results,
                        'probe' => [
                            'resolver_calls' => $GLOBALS['rz_authz_503_probe']['resolver_calls'],
                            'ability_calls' => $GLOBALS['rz_authz_503_probe']['ability_calls'],
                            'route_calls' => $GLOBALS['rz_authz_503_probe']['route_calls'],
                            'early_unavailable' => $GLOBALS['rz_authz_503_probe']['early_unavailable'],
                            'entry_principals' => $GLOBALS['rz_authz_503_probe']['entry_principals'],
                        ],
                    ], JSON_THROW_ON_ERROR);
                    PHP, \var_export(SYSTEM_ROOT, true), \var_export(SITES_FOLDER, true), \var_export($workerLog, true), \var_export($distCode, true)));

                $cmd = \escapeshellarg(PHP_BINARY) . ' ' . \escapeshellarg($script);
                $output = [];
                $exit = 0;
                \exec($cmd, $output, $exit);
                $this->assertSame(0, $exit, 'worker subprocess failed: ' . \implode("\n", $output));
                $payload = \json_decode(\implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(503, $payload['results'][0]['status']);
                $this->assertSame('ok:w1', $payload['results'][1]['body']);
                $this->assertSame(503, $payload['results'][2]['status']);
                $this->assertSame('ok:w2', $payload['results'][3]['body']);
                $this->assertSame('ok:w3', $payload['results'][4]['body']);
                $this->assertSame(404, $payload['results'][5]['status']);
                $this->assertSame('ok:w4', $payload['results'][6]['body']);
                $this->assertSame(\array_fill(0, 7, false), \array_column($payload['results'], 'unavailable_on_exit'), 'dispatch clears the outage latch on exit');
                $this->assertSame(\array_fill(0, 7, false), \array_column($payload['results'], 'resolved_on_exit'), 'dispatch clears the cached resolution on exit');
                $this->assertSame([1, 2, 1, 2, 2, 1, 2], \array_column($payload['results'], 'resolver_calls'));
                $this->assertSame(13, $payload['probe']['resolver_calls']);
                $this->assertSame(5, $payload['probe']['ability_calls']);
                $this->assertSame(5, $payload['probe']['route_calls']);
                $this->assertSame(\array_fill(0, 8, false), $payload['probe']['early_unavailable']);
                $this->assertSame(['boot', null, 'w1', null, 'w2', 'w3', 'w4'], $payload['probe']['entry_principals']);
                $workerLines = \array_values(\array_filter(\preg_split('/\R/', (string) \file_get_contents($workerLog)) ?: []));
                $this->assertCount(3, $workerLines);
                $this->assertStringNotContainsString('db-dsn-secret-down', \implode("\n", $workerLines));
            } finally {
                @\unlink($script);
                @\unlink($workerLog);
            }
        } finally {
            RuntimeMode::simulateWeb(false);
            \ini_set('error_log', (string) $previousLog);
            @\unlink($log);
            $_SERVER = $server;
            if (\session_status() === PHP_SESSION_ACTIVE) {
                \session_write_close();
            }
            if ($hadSession) {
                $_SESSION = $session;
            } else {
                unset($_SESSION);
            }
            $this->clearResponseServices();
            unset($GLOBALS['rz_authz_503_probe']);
            $this->removeDir($distPath);
        }
    }

    public function testNestedStandaloneMiddlewareCallsShareOneLookupAndResetAfterOutermost(): void
    {
        $calls = 0;
        $who = 'alice';
        $identity = new Identity();
        $identity->setResolver(static function () use (&$calls, &$who): Principal {
            ++$calls;

            return new Principal($who);
        }, 'vendor/auth');

        $outerMw = new Middleware(new Gate(), $this->recording($seen1), $identity);
        $innerMw = new Middleware(new Gate(), $this->recording($seen2), $identity);

        $observed = $outerMw->handle([], static function (array $ctx) use ($innerMw, $identity): array {
            $before = $identity->principal()?->id;
            $inside = $innerMw->handle($ctx, static fn (): ?string => $identity->principal()?->id);
            $after = $identity->principal()?->id;

            return [$before, $inside, $after];
        });

        $this->assertSame(['alice', 'alice', 'alice'], $observed);
        $this->assertSame(2, $calls, 'inner middleware resets on entry but does not reset on exit before outer continuation finishes');

        // Next independent top-level call starts fresh after outermost exit.
        $who = 'bob';
        $this->assertSame('bob', $outerMw->handle([], static fn (): ?string => $identity->principal()?->id));
        $this->assertSame(3, $calls);
    }

    public function testGateRefreshesColdBootPrincipalAfterSessionBecomesReady(): void
    {
        $result = $this->runSessionChangeRequest(endSessionOnEntry: false);

        $this->assertSame(['on_load' => null], $result['hook_principals']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('ok:u1', $result['body']);
        $this->assertSame([null, 'u1'], $result['resolved_users']);
    }

    public function testGateRefreshesPrincipalAfterEntryHookEndsSession(): void
    {
        $result = $this->runSessionChangeRequest(endSessionOnEntry: true);

        $this->assertSame(['on_entry' => 'u1'], $result['hook_principals']);
        $this->assertSame(401, $result['status']);
        $this->assertSame('unauthenticated', \json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR)['error']);
        $this->assertSame(['u1', null], $result['resolved_users']);
    }

    public function testNonAbilityRouteRefreshesColdBootPrincipalAfterSessionBecomesReady(): void
    {
        $result = $this->runSessionChangeRequest(endSessionOnEntry: false, path: '/open/');

        $this->assertSame(['on_load' => null], $result['hook_principals']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('ok:u1', $result['body']);
        $this->assertSame([null, 'u1'], $result['resolved_users']);
    }

    public function testNonAbilityRouteRefreshesPrincipalAfterEntryHookEndsSession(): void
    {
        $result = $this->runSessionChangeRequest(endSessionOnEntry: true, path: '/open/');

        $this->assertSame(['on_entry' => 'u1'], $result['hook_principals']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('ok:', $result['body']);
        $this->assertSame(['u1', null], $result['resolved_users']);
    }

    public function testNonAbilityRoutePreservesOutageLatchAndResetDoesNotInvokeResolver(): void
    {
        $calls = 0;
        $identity = new Identity();
        $identity->setResolver(static function () use (&$calls): Principal {
            if (++$calls === 1) {
                throw new RuntimeException('db-secret-down');
            }

            return new Principal('u1');
        }, 'vendor/auth');
        $mw = new Middleware(new Gate(), $this->recording($seen), $identity);

        // 1. A non-ability route whose handler never reads principal() does not call the resolver.
        $this->assertSame('idle', $mw->handle([], static fn (): string => 'idle'));
        $this->assertSame(0, $calls);

        // 2. An outage latched before a non-ability route survives Middleware::handle() without re-invoking the resolver.
        $log = \tempnam(\sys_get_temp_dir(), 'razy_authz_open_outage_');
        $this->assertNotFalse($log);
        $previousLog = \ini_set('error_log', $log);

        try {
            $this->assertNull($identity->principal());
            $this->assertTrue($identity->isUnavailable());
            $this->assertSame(1, $calls);

            $observed = $mw->handle([], static fn (): array => [
                'principal' => $identity->principal()?->id,
                'unavailable' => $identity->isUnavailable(),
            ]);

            $this->assertSame(['principal' => null, 'unavailable' => true], $observed);
            $this->assertSame(1, $calls, 'non-ability route keeps the outage latch and never calls the resolver again');
            $this->assertNull($seen);

            $lines = \array_values(\array_filter(\preg_split('/\R/', (string) \file_get_contents($log)) ?: []));
            $this->assertCount(1, $lines);
            $this->assertStringNotContainsString('db-secret-down', $lines[0]);
        } finally {
            \ini_set('error_log', (string) $previousLog);
            @\unlink($log);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testColdBootOnLoadOuterMiddlewareAndOnDisposeResolveIdentityOnce(bool $outage): void
    {
        $distCode = 'rz_authz_cold_' . \bin2hex(\random_bytes(4));
        $distPath = PathUtil::append(SITES_FOLDER, $distCode);
        $controller = PathUtil::append($distPath, 'acme', 'coldprobe', 'default', 'controller');
        \mkdir($controller, 0o777, true);
        \file_put_contents($distPath . '/dist.php', "<?php\nreturn ['dist' => '{$distCode}'];\n");
        \file_put_contents($distPath . '/acme/coldprobe/module.php', "<?php\nreturn ['module_code' => 'acme/coldprobe', 'author' => 't', 'description' => 't'];\n");
        \file_put_contents($distPath . '/acme/coldprobe/default/package.php', "<?php\nreturn ['alias' => 'coldprobe'];\n");
        \file_put_contents($controller . '/coldprobe.php', <<<'PHP'
            <?php
            use Razy\Authz\Principal;
            use Razy\Controller;
            use Razy\Http\RequestContext;
            use Razy\Http\Response;
            use Razy\Route;
            return new class(null) extends Controller {
                public function __onInit($agent): bool
                {
                    $agent->addRoute('/open', 'open');
                    $agent->addRoute('/guarded', (new Route('open'))->can('item.view'));
                    return true;
                }
                public function __onLoad($agent): bool
                {
                    $agent->identity(function (): ?Principal {
                        $state = &$GLOBALS['rz_authz_cold_probe'];
                        $state['resolver_calls']++;
                        if ($state['outage']) {
                            throw new RuntimeException('cold-boot-db-down');
                        }
                        return new Principal('cold-user');
                    });
                    $agent->addAuthzAbility('item.view', static fn (array $ctx): bool => ($ctx['principal'] ?? null) instanceof Principal);
                    $agent->resolveRequest(function (RequestContext $request): ?Response {
                        $GLOBALS['rz_authz_cold_probe']['phases']['resolver'] = $this->principal()?->id;
                        return null;
                    });
                    $GLOBALS['rz_authz_cold_probe']['phases']['on_load'] = $this->principal()?->id;
                    return true;
                }
                public function __onEntry(array $routedInfo): void
                {
                    $GLOBALS['rz_authz_cold_probe']['phases']['on_entry'] = $this->principal()?->id;
                }
                public function __onDispose(): void
                {
                    $state = &$GLOBALS['rz_authz_cold_probe'];
                    $state['phases']['on_dispose'] = $this->principal()?->id;
                    $state['phases']['on_dispose_unavailable'] = $state['identity']->isUnavailable();
                }
            };
            PHP);
        \file_put_contents($controller . '/coldprobe.open.php', <<<'PHP'
            <?php
            return function (): void {
                $GLOBALS['rz_authz_cold_probe']['phases']['route'] = $this->principal()?->id;
                echo 'ok:' . ($this->principal()?->id ?? 'none');
            };
            PHP);

        $GLOBALS['rz_authz_cold_probe'] = [
            'outage' => $outage,
            'resolver_calls' => 0,
            'phases' => [],
        ];

        $server = $_SERVER;
        $hadSession = isset($_SESSION);
        $session = $_SESSION ?? null;
        $log = \tempnam(\sys_get_temp_dir(), 'razy_authz_cold_log');
        $this->assertNotFalse($log);
        $previousLog = \ini_set('error_log', $log);

        try {
            RuntimeMode::simulateWeb(true);
            $_SERVER['HTTP_HOST'] = 'example.test';
            $_SERVER['SERVER_NAME'] = 'example.test';
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['HTTP_ACCEPT'] = 'application/json';
            unset($_SERVER['HTTP_X_REQUESTED_WITH']);

            $path = $outage ? '/guarded/' : '/open/';
            $_SERVER['REQUEST_URI'] = $path;

            $domain = (new ReflectionClass(Domain::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(Domain::class, 'app'))->setValue($domain, new Application());
            (new ReflectionProperty(Domain::class, 'domain'))->setValue($domain, 'example.test');
            $dist = new Distributor($distCode, '*', $domain, '/', $path);
            (new ReflectionProperty(Domain::class, 'distributor'))->setValue($domain, $dist);
            $identity = $dist->getAuthzIdentity();
            $GLOBALS['rz_authz_cold_probe']['identity'] = $identity;

            // Prepend an outer global middleware ahead of AuthzMiddleware to verify
            // both before-$next and after-$next reads share the single request lookup.
            $router = $dist->getRouter();
            $globalMwProp = new ReflectionProperty(RouteDispatcher::class, 'globalMiddleware');
            /** @var list<mixed> $existingMw */
            $existingMw = $globalMwProp->getValue($router);
            \array_unshift($existingMw, static function (array $ctx, Closure $next) use ($identity): mixed {
                $GLOBALS['rz_authz_cold_probe']['phases']['outer_before'] = $identity->principal()?->id;
                $result = $next($ctx);
                $GLOBALS['rz_authz_cold_probe']['phases']['outer_after'] = $identity->principal()?->id;

                return $result;
            });
            $globalMwProp->setValue($router, $existingMw);

            $dist->initialize();

            Headers::startCapture();
            \ob_start();
            try {
                $dist->matchRoute();
            } finally {
                $body = (string) \ob_get_clean();
                $captured = Headers::stopCapture();
            }

            $domain->dispose();

            $this->assertSame($outage ? 1 : 2, $GLOBALS['rz_authz_cold_probe']['resolver_calls'], 'outage latches to one lookup; healthy route refreshes at middleware then shares through __onDispose');
            $this->assertFalse($identity->isUnavailable(), 'Domain::dispose() resets cached identity after __onDispose()');

            if ($outage) {
                $this->assertSame(503, $captured['status']);
                $this->assertSame([
                    'on_load' => null,
                    'resolver' => null,
                    'on_entry' => null,
                    'outer_before' => null,
                    'outer_after' => null,
                    'on_dispose' => null,
                    'on_dispose_unavailable' => true,
                ], $GLOBALS['rz_authz_cold_probe']['phases']);
                $lines = \array_values(\array_filter(\preg_split('/\R/', (string) \file_get_contents($log)) ?: []));
                $this->assertCount(1, $lines);
                $this->assertStringNotContainsString('cold-boot-db-down', $lines[0]);
            } else {
                $this->assertSame('ok:cold-user', $body);
                $this->assertSame([
                    'on_load' => 'cold-user',
                    'resolver' => 'cold-user',
                    'on_entry' => 'cold-user',
                    'outer_before' => 'cold-user',
                    'route' => 'cold-user',
                    'outer_after' => 'cold-user',
                    'on_dispose' => 'cold-user',
                    'on_dispose_unavailable' => false,
                ], $GLOBALS['rz_authz_cold_probe']['phases']);
            }
        } finally {
            RuntimeMode::simulateWeb(false);
            \ini_set('error_log', (string) $previousLog);
            @\unlink($log);
            $_SERVER = $server;
            if (\session_status() === PHP_SESSION_ACTIVE) {
                \session_write_close();
            }
            if ($hadSession) {
                $_SESSION = $session;
            } else {
                unset($_SESSION);
            }
            $this->clearResponseServices();
            unset($GLOBALS['rz_authz_cold_probe']);
            $this->removeDir($distPath);
        }
    }

    // ── Denial rendering ──────────────────────────────────────

    public function testHtmlSignedOutRedirectsToTheConfiguredLogin(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/chat/42?tab=files';
        $deny = new class(loginUrl: '/login') extends Denial {
            /** @var list<string> */
            public array $sent = [];

            protected function sendHeader(string $header, int $status = 0): void
            {
                $this->sent[] = $header . ($status ? " ({$status})" : '');
            }
        };

        \ob_start();
        $deny(['module' => 'vendor/chat', 'route' => '/chat/', 'unauthenticated' => true], 'chat.use', false);
        $body = (string) \ob_get_clean();

        $this->assertContains('Location: /login?next=%2Fchat%2F42%3Ftab%3Dfiles (302)', $deny->sent);
        $this->assertSame('', $body);
    }

    public function testJsonSignedOutIs401(): void
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $deny = new class(loginUrl: '/login') extends Denial {
            /** @var list<string> */
            public array $sent = [];

            protected function sendHeader(string $header, int $status = 0): void
            {
                $this->sent[] = $header . ($status ? " ({$status})" : '');
            }
        };

        \ob_start();
        $deny(['module' => 'vendor/chat', 'unauthenticated' => true], 'chat.use', false);
        $payload = \json_decode((string) \ob_get_clean(), true);

        $this->assertContains('HTTP/1.1 401 (401)', $deny->sent);
        $this->assertSame('unauthenticated', $payload['error']);
        $this->assertSame('/login', $payload['login']);
    }

    public function testDefaultPagesDoNotNameModulesOrRoutes(): void
    {
        $deny = new Denial();
        foreach ([[false, false], [true, false], [false, true]] as [$undefined, $signedOut]) {
            \ob_start();
            $deny(['module' => 'secret/internal', 'route' => '/hidden/admin/', 'unauthenticated' => $signedOut], 'ops.secret', $undefined);
            $body = (string) \ob_get_clean();
            $this->assertStringNotContainsString('secret/internal', $body);
            $this->assertStringNotContainsString('/hidden/admin/', $body);
            $this->assertStringNotContainsString('ops.secret', $body, 'the HTML page names no ability either');
        }
    }

    public function testJsonForbiddenKeepsTheAbilityButNotTheModule(): void
    {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        \ob_start();
        (new Denial())(['module' => 'secret/internal', 'route' => '/r/'], 'user.manage', false);
        $payload = \json_decode((string) \ob_get_clean(), true);
        $this->assertSame('authz-denied', $payload['error']);
        $this->assertSame('user.manage', $payload['ability']);
        $this->assertArrayNotHasKey('module', $payload);
    }

    public function testCustomRendererOwnsTheAnswer(): void
    {
        $got = null;
        $deny = new Denial(renderer: static function (Refusal $r) use (&$got): void {
            $got = $r;
            echo 'custom';
        });

        \ob_start();
        $deny(['module' => 'vendor/chat', 'route' => '/chat/', 'unauthenticated' => true], 'chat.use', false);
        $body = (string) \ob_get_clean();

        $this->assertSame('custom', $body);
        $this->assertInstanceOf(Refusal::class, $got);
        $this->assertSame(401, $got->status);
        $this->assertTrue($got->unauthenticated);
        $this->assertFalse($got->unavailable);
        $this->assertSame('chat.use', $got->ability);
        $this->assertSame('vendor/chat', $got->context['module']);
    }

    public function testLoginUrlMustBeALocalPath(): void
    {
        foreach (['https://evil.example/login', '//evil.example', 'login', "/ok\r\nX: y"] as $bad) {
            try {
                Denial::fromConfig(['login_url' => $bad]);
                $this->fail('accepted ' . $bad);
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertInstanceOf(Denial::class, Denial::fromConfig(['login_url' => '/login']));
        $this->assertInstanceOf(Denial::class, Denial::fromConfig([]));
    }

    // ── Wiring ────────────────────────────────────────────────

    public function testControllerPrincipalReadsTheDistIdentity(): void
    {
        $module = $this->createMock(\Razy\Module::class);
        $module->method('getAuthzIdentity')->willReturn($this->identity(new Principal('99')));
        $controller = new class($module) extends \Razy\Controller {};

        $this->assertSame('99', $controller->principal()?->id);
    }

    public function testControllerPrincipalIgnoresAnotherDistsContainerBinding(): void
    {
        // Two dists sharing an Application: the later one rebinds Identity in the
        // shared container. A controller must still read its own dist's identity.
        $container = new \Razy\Container();
        $container->instance(Identity::class, $this->identity(new Principal('other-dist')));
        $module = $this->createMock(\Razy\Module::class);
        $module->method('getContainer')->willReturn($container);
        $module->method('getAuthzIdentity')->willReturn($this->identity(new Principal('own-dist')));
        $controller = new class($module) extends \Razy\Controller {};

        $this->assertSame('own-dist', $controller->principal()?->id);
    }

    public function testControllerPrincipalIsNullWithoutAnIdentity(): void
    {
        $module = $this->createMock(\Razy\Module::class);
        $module->method('getAuthzIdentity')->willReturn(new Identity());
        $controller = new class($module) extends \Razy\Controller {};

        $this->assertNull($controller->principal());
        $this->assertNull((new class() extends \Razy\Controller {})->principal());
    }

    public function testDistributorWiresIdentityDenialAndConfig(): void
    {
        $dist = \str_replace("\r\n", "\n", (string) \file_get_contents(SYSTEM_ROOT . '/src/library/Razy/Distributor.php'));
        $this->assertStringContainsString('AuthzDenial::fromConfig($authz,', $dist);
        $this->assertStringContainsString('new AuthzMiddleware($this->authzGate, $this->authzDenial->__invoke(...), $this->authzIdentity)', $dist);
        $this->assertStringContainsString('$container->instance(AuthzIdentity::class, $this->authzIdentity);', $dist);
        $this->assertStringContainsString('$this->authzIdentity->reset();', $dist);

        $agent = (string) \file_get_contents(SYSTEM_ROOT . '/src/library/Razy/Agent.php');
        $this->assertStringContainsString('public function identity(callable $resolver): static', $agent);
        $this->assertStringContainsString('public function onAuthzDenied(callable $renderer): static', $agent);
    }

    public function testRendererHasOneOwner(): void
    {
        $deny = new Denial();
        $deny->setRenderer(static function (Refusal $r): void {
        }, 'vendor/a');
        $this->expectException(LogicException::class);
        $deny->setRenderer(static function (Refusal $r): void {
        }, 'vendor/b');
    }

    // ── helpers ───────────────────────────────────────────────

    /** @return array{status: int, body: string, hook_principals: array<string, ?string>, resolved_users: list<?string>} */
    private function runSessionChangeRequest(bool $endSessionOnEntry, string $path = '/guarded/'): array
    {
        $distCode = 'rz_authz_session_' . \bin2hex(\random_bytes(4));
        $distPath = PathUtil::append(SITES_FOLDER, $distCode);
        $server = $_SERVER;
        $hadSession = isset($_SESSION);
        $session = $_SESSION ?? null;
        $simulatedWeb = RuntimeMode::isSimulatedWeb();

        try {
            $this->writeSessionChangeModule($distPath, $distCode);
            $GLOBALS['rz_authz_session_probe'] = [
                'end_session_on_entry' => $endSessionOnEntry,
                'hook_principals' => [],
                'resolved_users' => [],
            ];
            RuntimeMode::simulateWeb(true);
            $_SESSION = [];
            $_SERVER['HTTP_HOST'] = 'example.test';
            $_SERVER['SERVER_NAME'] = 'example.test';
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = $path;
            $_SERVER['HTTP_ACCEPT'] = 'application/json';

            $domain = $this->createStub(Domain::class);
            $domain->method('getDomainName')->willReturn('example.test');
            $dist = new Distributor($distCode, '*', $domain, '/', $path);
            $dist->initialize();

            Headers::startCapture();
            \ob_start();
            try {
                $dist->matchRoute();
            } finally {
                $body = (string) \ob_get_clean();
                $captured = Headers::stopCapture();
            }

            return [
                'status' => $captured['status'],
                'body' => $body,
                'hook_principals' => $GLOBALS['rz_authz_session_probe']['hook_principals'],
                'resolved_users' => $GLOBALS['rz_authz_session_probe']['resolved_users'],
            ];
        } finally {
            RuntimeMode::simulateWeb($simulatedWeb);
            $_SERVER = $server;
            if (\session_status() === PHP_SESSION_ACTIVE) {
                \session_write_close();
            }
            if (!$hadSession) {
                unset($_SESSION);
            } else {
                $_SESSION = $session;
            }
            $this->clearResponseServices();
            unset($GLOBALS['rz_authz_session_probe']);
            $this->removeDir($distPath);
        }
    }

    private function writeSessionChangeModule(string $distPath, string $distCode): void
    {
        $controller = PathUtil::append($distPath, 'acme', 'sessionprobe', 'default', 'controller');
        \mkdir($controller, 0o777, true);
        \file_put_contents($distPath . '/dist.php', "<?php\nreturn ['dist' => '{$distCode}'];\n");
        \file_put_contents($distPath . '/acme/sessionprobe/module.php', "<?php\nreturn ['module_code' => 'acme/sessionprobe', 'author' => 't', 'description' => 't'];\n");
        \file_put_contents($distPath . '/acme/sessionprobe/default/package.php', "<?php\nreturn ['alias' => 'sessionprobe'];\n");
        \file_put_contents($controller . '/sessionprobe.php', <<<'PHP'
            <?php
            use Razy\Agent;
            use Razy\Authz\Principal;
            use Razy\Controller;
            use Razy\Route;
            return new class(null) extends Controller {
                public function __onInit(Agent $agent): bool
                {
                    $agent->addRoute('/guarded', (new Route('guarded'))->can('session.view'));
                    $agent->addRoute('/open', 'guarded');
                    return true;
                }
                public function __onLoad(Agent $agent): bool
                {
                    $agent->identity(static function (): ?Principal {
                        $user = $_SESSION['authz_user'] ?? null;
                        $GLOBALS['rz_authz_session_probe']['resolved_users'][] = $user;
                        return $user === null ? null : new Principal($user);
                    });
                    $agent->addAuthzAbility('session.view', static fn (array $ctx): bool => $ctx['principal']->id === 'u1');
                    $state = &$GLOBALS['rz_authz_session_probe'];
                    if (!$state['end_session_on_entry']) {
                        $state['hook_principals']['on_load'] = $this->principal()?->id;
                    }
                    return true;
                }
                public function __onReady(): void
                {
                    $_SESSION['authz_user'] = 'u1';
                }
                public function __onEntry(array $routedInfo): void
                {
                    $state = &$GLOBALS['rz_authz_session_probe'];
                    if ($state['end_session_on_entry']) {
                        $state['hook_principals']['on_entry'] = $this->principal()?->id;
                        unset($_SESSION['authz_user']);
                    }
                }
            };
            PHP);
        \file_put_contents($controller . '/sessionprobe.guarded.php', <<<'PHP'
            <?php
            return function (): void {
                echo 'ok:' . $this->principal()?->id;
            };
            PHP);
    }

    private function identity(?Principal $principal): Identity
    {
        $identity = new Identity();
        $identity->setResolver(static fn (): ?Principal => $principal, 'vendor/auth');

        return $identity;
    }

    private function clearResponseServices(): void
    {
        SecurityHeaders::setCurrent(null);
        Assets::setCurrent(null);
        RzxHost::setCurrent(null);
    }

    private function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach ((array) \scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            \is_dir($path) ? $this->removeDir($path) : @\unlink($path);
        }
        @\rmdir($dir);
    }

    /**
     * @param array<string, mixed>|null $seen
     */
    private function recording(?array &$seen): Closure
    {
        $seen = null;

        return static function (array $context, string $ability, bool $undefined = false) use (&$seen): null {
            $seen = [
                'ability' => $ability,
                'undefined' => $undefined,
                'unauthenticated' => ($context['unauthenticated'] ?? false) === true,
                'unavailable' => ($context['unavailable'] ?? false) === true,
            ];

            return null;
        };
    }
}
