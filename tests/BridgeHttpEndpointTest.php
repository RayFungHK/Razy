<?php

/**
 * R1: the HTTP bridge end to end, through a real dist and the in-process test
 * client: the endpoint answers in the resolver stage, verifies, checks the key's
 * allow-list, and runs the command through the module's own bridge door
 * (bridge registry + __onBridgeCall with the key's source). Every refusal is a
 * JSON answer that names no internals, and a refused call never runs a handler.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\BridgeRejection;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpSigner;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Distributor;
use Razy\Domain;
use Razy\Error\ErrorRenderer;
use Razy\Error\ErrorReporter;
use Razy\Exception\ConfigurationException;
use Razy\Logger;
use Razy\Testing\Client;
use Razy\Testing\TestResponse;
use Razy\Util\PathUtil;
use ReflectionMethod;

#[CoversClass(HttpEndpoint::class)]
final class BridgeHttpEndpointTest extends TestCase
{
    private const DIST = 'r1_bridge_http_fixture';

    private const SECRET = 'endpoint-test-secret-0123456789abcdef';

    private BridgeKey $key;

    /** @var resource */
    private $stderr;

    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->key = new BridgeKey('k-1', self::SECRET, 'worker-a', ['acme/notes:put', 'acme/notes:boom', 'acme/notes:locked', 'acme/notes:missing', 'acme/notes:hookboom', 'acme/ghost:*']);
        $GLOBALS['r1_ran'] = [];
        $GLOBALS['r1_gate'] = [];
        $GLOBALS['r1_rejected'] = [];
        $GLOBALS['r1_endpoint'] = new HttpEndpoint(
            new HttpVerifier([$this->key], new ArrayNonceStore()),
            onReject: static function (BridgeRejection $r): void {
                $GLOBALS['r1_rejected'][] = $r->reason;
            },
        );
        $this->makeDist();
        $stream = \fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $this->stderr = $stream;
        ErrorRenderer::useCliStream($this->stderr);
        // the failing handler's exception is logged server-side; keep it out of the test output
        ErrorReporter::setLogger(new Logger());
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        ErrorRenderer::useCliStream(null);
        ErrorReporter::setLogger(null);
        unset($GLOBALS['r1_ran'], $GLOBALS['r1_gate'], $GLOBALS['r1_rejected'], $GLOBALS['r1_endpoint'], $_ENV['RAZY_BRIDGE_SECRET']);
        $this->removeDir(PathUtil::append(SITES_FOLDER, self::DIST));
    }

    public function testSignedCallRunsThroughTheModuleGateWithTheKeySource(): void
    {
        $response = $this->call('acme/notes', 'put', ['n-1', 'Hello']);

        $this->assertSame(200, $response->status());
        $this->assertSame(['ok' => true, 'data' => ['stored' => 'n-1:Hello']], $response->json());
        $this->assertSame('application/json; charset=UTF-8', $response->header('Content-Type'));
        $this->assertSame([['worker-a', 'put']], $GLOBALS['r1_gate']);
        $this->assertSame(['put'], $GLOBALS['r1_ran']);
    }

    public function testNamedArgumentsBind(): void
    {
        $response = $this->call('acme/notes', 'put', ['title' => 'T', 'id' => 'n-2']);

        $this->assertSame(['ok' => true, 'data' => ['stored' => 'n-2:T']], $response->json());
    }

    public function testReplayedRequestIsRefusedAndDoesNotRunTwice(): void
    {
        $body = HttpSigner::body('acme/notes', 'put', ['n-1', 'x']);
        $headers = HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body);

        $this->assertSame(200, $this->post($headers, $body)->status());
        $replay = $this->post($headers, $body);

        $this->assertSame(401, $replay->status());
        $this->assertSame(['ok' => false, 'error' => 'unauthorized'], $replay->json());
        $this->assertSame(['put'], $GLOBALS['r1_ran']);
        $this->assertSame([BridgeRejection::REPLAY], $GLOBALS['r1_rejected']);
    }

    public function testCommandOutsideTheKeyAllowListIsForbiddenBeforeTheModule(): void
    {
        $response = $this->call('acme/notes', 'wipe', []);

        $this->assertSame(403, $response->status());
        $this->assertSame(['ok' => false, 'error' => 'forbidden'], $response->json());
        $this->assertSame([], $GLOBALS['r1_gate'], 'the module gate is not even asked');
        $this->assertSame([], $GLOBALS['r1_ran']);
    }

    public function testModuleGateDenialIsForbidden(): void
    {
        $response = $this->call('acme/notes', 'locked', []);

        $this->assertSame(403, $response->status());
        $this->assertSame([['worker-a', 'locked']], $GLOBALS['r1_gate']);
        $this->assertSame([], $GLOBALS['r1_ran']);
        $this->assertSame([BridgeRejection::DENIED], $GLOBALS['r1_rejected']);
    }

    public function testUnknownCommandAndUnknownModuleLookTheSame(): void
    {
        $missingCommand = $this->call('acme/notes', 'missing', []);
        $missingModule = $this->call('acme/ghost', 'put', []);

        $this->assertSame([404, 404], [$missingCommand->status(), $missingModule->status()]);
        $this->assertSame($missingCommand->body(), $missingModule->body());
        $this->assertSame(['ok' => false, 'error' => 'unknown_command'], $missingModule->json());
    }

    public function testFailingHandlerAnswersJsonWithoutItsMessageOrTrace(): void
    {
        $response = $this->call('acme/notes', 'boom', []);

        $this->assertSame(500, $response->status());
        $this->assertSame('{"ok":false,"error":"command_failed"}', $response->body());
    }

    public function testControllerErrorHookThatThrowsStillAnswersJson(): void
    {
        $response = $this->call('acme/notes', 'hookboom', []);

        $this->assertSame(500, $response->status());
        $this->assertSame('{"ok":false,"error":"command_failed"}', $response->body(), 'no dist error page, no hook message');
        $this->assertSame(['boom', 'hook'], $GLOBALS['r1_ran'], 'the handler ran, then the hook threw');
    }

    public function testJsonNestingIsBoundedAtTheDocumentedDepth(): void
    {
        // json_decode depth 64: 63 levels of arrays and objects parse, 64 do not
        $deep = static fn (int $levels): string => '{"module":"acme/notes","command":"missing","args":' . \str_repeat('[', $levels - 1) . \str_repeat(']', $levels - 1) . '}';

        $inside = $this->post(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $deep(63)), $deep(63));
        $over = $this->post(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $deep(64)), $deep(64));

        $this->assertSame([404, 'unknown_command'], [$inside->status(), $inside->json()['error']], 'parsed, then the command is looked up');
        $this->assertSame([400, 'bad_body'], [$over->status(), $over->json()['error']]);
    }

    public function testTheBridgePathIsMarkedSessionlessOnTheDist(): void
    {
        $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'bridge.example.test';
        $domain = $this->createStub(Domain::class);
        $domain->method('getDomainName')->willReturn('bridge.example.test');
        $dist = new Distributor(self::DIST, '*', $domain, '/', '/');
        $dist->initialize();
        $resolver = $dist->getRequestResolver();

        $this->assertTrue($resolver->isSessionless(HttpEndpoint::DEFAULT_PATH));
        $this->assertTrue($resolver->isSessionless(HttpEndpoint::DEFAULT_PATH . '/'));
        $this->assertFalse($resolver->isSessionless('/notes/hello'));
        $this->assertFalse($resolver->isSessionless('/'));
        $source = (string) \file_get_contents((string) (new ReflectionMethod(Distributor::class, 'setSession'))->getFileName());
        $this->assertStringContainsString('WEB_MODE && !$this->requestResolver->isSessionless($this->urlQuery)', $source, 'setSession() skips session_start() there');
    }

    public function testRequestsThatAreNotWellFormedBridgeCalls(): void
    {
        $body = HttpSigner::body('acme/notes', 'put', ['n', 't']);
        $headers = HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body);
        $client = new Client(['/' => self::DIST], 'bridge.example.test');

        $cases = [
            'GET' => [$client->request('GET', HttpEndpoint::DEFAULT_PATH, $headers), 405],
            'form body' => [$client->request('POST', HttpEndpoint::DEFAULT_PATH, ['Content-Type' => 'text/plain'] + $headers, $body), 415],
            'query string' => [$client->request('POST', HttpEndpoint::DEFAULT_PATH . '?x=1', $headers, $body), 400],
            'no signature' => [$client->request('POST', HttpEndpoint::DEFAULT_PATH, ['Content-Type' => 'application/json'], $body), 400],
        ];
        foreach ($cases as $label => [$response, $status]) {
            $this->assertSame($status, $response->status(), $label);
            $this->assertFalse($response->json()['ok'], $label);
        }
        $this->assertSame([], $GLOBALS['r1_ran']);
    }

    public function testSignedBodiesThatAreNotCallsAreRefused(): void
    {
        foreach ([
            'not JSON' => '{"module":',
            'source claimed in the body' => '{"module":"acme/notes","command":"put","args":[],"source":"admin"}',
            'scalar args' => '{"module":"acme/notes","command":"put","args":"x"}',
            'bad module code' => '{"module":"../notes","command":"put"}',
            'list body' => '["acme/notes","put"]',
        ] as $label => $body) {
            $response = $this->post(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body), $body);
            $this->assertSame([400, 'bad_body'], [$response->status(), $response->json()['error']], $label);
        }
        $this->assertSame([], $GLOBALS['r1_ran']);
    }

    public function testOversizedBodyIsRefusedBeforeVerification(): void
    {
        $GLOBALS['r1_endpoint'] = new HttpEndpoint(new HttpVerifier([$this->key], new ArrayNonceStore()), maxBodyBytes: 64);
        $body = HttpSigner::body('acme/notes', 'put', [\str_repeat('x', 100), 't']);

        $response = $this->post(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body), $body);

        $this->assertSame(413, $response->status());
        $this->assertSame([], $GLOBALS['r1_ran']);
    }

    public function testDistSecretGateStillHoldsAndTheEndpointPassesIt(): void
    {
        $_ENV['RAZY_BRIDGE_SECRET'] = $_SERVER['RAZY_BRIDGE_SECRET'] = 'dist-bridge-secret-0123456789abcdef';

        $response = $this->call('acme/notes', 'put', ['n-3', 'x']);

        $this->assertSame(['ok' => true, 'data' => ['stored' => 'n-3:x']], $response->json());
    }

    public function testOtherPathsStillReachTheRouteTable(): void
    {
        $response = (new Client(['/' => self::DIST], 'bridge.example.test'))->get('/notes/hello/');

        $this->assertSame('hello', $response->body());
    }

    public function testEndpointConfigurationIsChecked(): void
    {
        $verifier = new HttpVerifier([$this->key], new ArrayNonceStore());
        foreach (['no slash' => ['bridge', 10], 'traversal' => ['/a/../b', 10], 'zero limit' => ['/b', 0], 'over limit' => ['/b', HttpEndpoint::MAX_BODY_LIMIT + 1]] as $label => [$path, $max]) {
            try {
                new HttpEndpoint($verifier, $path, $max);
                $this->fail("{$label} must be refused");
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private function call(string $module, string $command, array $args): TestResponse
    {
        $body = HttpSigner::body($module, $command, $args);

        return $this->post(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body), $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function post(array $headers, string $body): TestResponse
    {
        return (new Client(['/' => self::DIST], 'bridge.example.test'))->request('POST', HttpEndpoint::DEFAULT_PATH, $headers, $body);
    }

    private function makeDist(): void
    {
        $root = PathUtil::append(SITES_FOLDER, self::DIST);
        $controller = PathUtil::append($root, 'acme', 'notes', 'default', 'controller');
        \mkdir($controller, 0o777, true);
        \file_put_contents($root . '/dist.php', "<?php\nreturn ['dist' => '" . self::DIST . "'];\n");
        \file_put_contents($root . '/acme/notes/module.php', "<?php\nreturn ['module_code' => 'acme/notes', 'author' => 't', 'description' => 't'];\n");
        \file_put_contents($root . '/acme/notes/default/package.php', "<?php\nreturn ['alias' => 'notes'];\n");
        \file_put_contents($controller . '/notes.php', <<<'PHP'
            <?php
            use Razy\Controller;
            return new class(null) extends Controller {
                public function __onInit($agent): bool
                {
                    $agent->addBridgeCommand(['put' => 'put', 'boom' => 'boom', 'locked' => 'put', 'wipe' => 'put', 'hookboom' => 'boom']);
                    $agent->addLazyRoute(['hello' => 'hello']);
                    return true;
                }
                public function __onLoad($agent): bool
                {
                    $agent->serveBridgeHttp($GLOBALS['r1_endpoint']);
                    return true;
                }
                public function __onError(string $path, \Throwable $exception): void
                {
                    if ($path === 'hookboom') {
                        $GLOBALS['r1_ran'][] = 'hook';
                        throw new \LogicException('hook detail /srv/secret.sql');
                    }
                    parent::__onError($path, $exception);
                }
                public function __onBridgeCall(string $source, string $command): bool
                {
                    $GLOBALS['r1_gate'][] = [$source, $command];
                    return $command !== 'locked';
                }
            };
            PHP);
        \file_put_contents($controller . '/notes.put.php', "<?php\nreturn function (string \$id, string \$title) {\n\$GLOBALS['r1_ran'][] = 'put';\nreturn ['stored' => \$id . ':' . \$title];\n};\n");
        \file_put_contents($controller . '/notes.boom.php', "<?php\nreturn function () {\n\$GLOBALS['r1_ran'][] = 'boom';\nthrow new \\RuntimeException('internal detail /srv/secret.sql');\n};\n");
        \file_put_contents($controller . '/notes.hello.php', "<?php\nreturn function () {\necho 'hello';\n};\n");
    }

    private function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach ((array) \scandir($dir) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            \is_dir($p) ? $this->removeDir($p) : \unlink($p);
        }
        \rmdir($dir);
    }
}
