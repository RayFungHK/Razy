<?php

/**
 * R1b: what the HTTP bridge answers after the signature, through a real dist:
 * a handler's typed refusal (one status per kind, only the kind leaves, the nonce
 * is used), Retry-After on every 503, the response cap (refused whole, after the
 * command ran) and Content-Length on every answer.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\BridgeRefusal;
use Razy\Bridge\BridgeRejection;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpSigner;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Bridge\NonceStore\NonceStoreException;
use Razy\Bridge\NonceStore\NonceStoreInterface;
use Razy\Error\ErrorRenderer;
use Razy\Error\ErrorReporter;
use Razy\Exception\ConfigurationException;
use Razy\Logger;
use Razy\Testing\Client;
use Razy\Testing\TestResponse;

#[CoversClass(HttpEndpoint::class)]
#[CoversClass(BridgeRefusal::class)]
#[CoversClass(BridgeRejection::class)]
final class BridgeHttpRefusalTest extends TestCase
{
    private const DIST = 'r1b_bridge_http_refusal';

    private const SECRET = 'refusal-test-secret-0123456789abcdef';

    /** Text the handler and the gate put in the refusal's cause: it must never reach the caller */
    private const LEAK = 'secret.sql';

    private BridgeKey $key;

    /** @var resource */
    private $stderr;

    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->key = new BridgeKey('k-1', self::SECRET, 'worker-a', ['acme/notes:*']);
        $GLOBALS['r1_ran'] = [];
        $GLOBALS['r1_gate'] = [];
        $GLOBALS['r1_rejected'] = [];
        $this->mount();
        BridgeHttpFixture::make(self::DIST);
        $stream = \fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $this->stderr = $stream;
        ErrorRenderer::useCliStream($this->stderr);
        ErrorReporter::setLogger(new Logger());
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        ErrorRenderer::useCliStream(null);
        ErrorReporter::setLogger(null);
        unset($GLOBALS['r1_ran'], $GLOBALS['r1_gate'], $GLOBALS['r1_rejected'], $GLOBALS['r1_endpoint']);
        BridgeHttpFixture::remove(self::DIST);
    }

    public function testEachRefusalKindAnswersItsStatusAndOnlyItsKind(): void
    {
        $expected = ['not_found' => 404, 'invalid_input' => 422, 'forbidden' => 403, 'conflict' => 409, 'too_large' => 413, 'unavailable' => 503];
        $this->assertSame($expected, BridgeRefusal::STATUS, 'the kind list is closed and documented');

        foreach ($expected as $kind => $status) {
            $response = $this->call('refuse', [$kind]);

            $this->assertSame($status, $response->status(), $kind);
            $this->assertSame('{"ok":false,"error":"refused","kind":"' . $kind . '"}', $response->body(), $kind);
            $this->assertSame('application/json; charset=UTF-8', $response->header('Content-Type'), $kind);
        }
        $this->assertSame(\array_fill(0, 6, 'refuse'), $GLOBALS['r1_ran'], 'each refusal came from the handler');
        $this->assertSame(\array_fill(0, 6, BridgeRejection::REFUSED), $GLOBALS['r1_rejected'], 'onReject is told');
    }

    public function testARefusalLeaksNeitherItsMessageNorItsCause(): void
    {
        $seen = [];
        $this->mount(onReject: static function (BridgeRejection $r) use (&$seen): void {
            $seen[] = $r;
        });

        foreach (['refuse' => ['forbidden'], 'gaterefuse' => []] as $command => $args) {
            $response = $this->call($command, $args);

            $everything = $response->body() . \json_encode($response->headers());
            $this->assertStringNotContainsString(self::LEAK, $everything, $command);
            $this->assertStringNotContainsString('cause', $everything, $command);
            $this->assertStringNotContainsString('Bridge call refused', $everything, 'not even the fixed message');
        }
        $this->assertCount(2, $seen);
        foreach ($seen as $rejection) {
            $this->assertNull($rejection->getPrevious(), 'the rejection onReject sees does not chain the cause');
            $this->assertStringNotContainsString(self::LEAK, $rejection->getMessage() . \json_encode(\get_object_vars($rejection)));
        }
    }

    public function testARefusalCarriesExactlyTheHeadersOfAnAnswerAndNoErrorId(): void
    {
        $names = static fn (TestResponse $r): array => \array_keys($r->headers());
        $answer = $names($this->call('put', ['n', 't']));
        $this->assertSame(['content-type', 'content-length', 'cache-control', 'x-content-type-options'], \array_values(\array_intersect($answer, ['content-type', 'content-length', 'cache-control', 'x-content-type-options', 'retry-after', 'x-error-id'])), 'the bridge headers of an answer');

        foreach (['conflict' => $answer, 'unavailable' => [...$answer, 'retry-after']] as $kind => $expected) {
            $refused = $this->call('refuse', [$kind]);
            $this->assertEqualsCanonicalizing($expected, $names($refused), $kind);
            $this->assertNull($refused->header('X-Error-Id'), 'the id of the log record that holds the cause does not leave');
        }
        $gate = $this->call('gaterefuse', []);
        $this->assertEqualsCanonicalizing($answer, $names($gate), 'a refusal from the gate too');

        // unchanged from before: an ordinary failure keeps the renderer's error id
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $this->call('boom', [])->header('X-Error-Id'));
    }

    public function testARefusalWithoutAValidKindIsAnOrdinaryFailure(): void
    {
        $response = $this->call('refusebare', []);

        $this->assertSame([500, '{"ok":false,"error":"command_failed"}'], [$response->status(), $response->body()]);
        $this->assertSame(['refusebare'], $GLOBALS['r1_ran']);
        try {
            \unserialize('O:' . \strlen(BridgeRefusal::class) . ':"' . BridgeRefusal::class . '":1:{s:4:"kind";s:6:"teapot";}');
            $this->fail('a refusal must not be unserialized');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testTheModuleGateMayRefuseWithAKindToo(): void
    {
        $response = $this->call('gaterefuse', []);

        $this->assertSame([409, ['ok' => false, 'error' => 'refused', 'kind' => 'conflict']], [$response->status(), $response->json()]);
        $this->assertSame([], $GLOBALS['r1_ran'], 'the handler did not run');
    }

    public function testARefusalUsesUpTheNonce(): void
    {
        $body = HttpSigner::body('acme/notes', 'refuse', ['conflict']);
        $headers = HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body);

        $this->assertSame(409, $this->post($headers, $body)->status());
        $replay = $this->post($headers, $body);

        $this->assertSame([401, ['ok' => false, 'error' => 'unauthorized']], [$replay->status(), $replay->json()]);
        $this->assertSame(['refuse'], $GLOBALS['r1_ran'], 'the refused call is not run twice');
    }

    public function testAKindOutsideTheListAndAnOrdinaryExceptionStayCommandFailed(): void
    {
        $badKind = $this->call('refuse', ['teapot']);
        $ordinary = $this->call('boom', []);

        foreach ([$badKind, $ordinary] as $response) {
            $this->assertSame([500, '{"ok":false,"error":"command_failed"}'], [$response->status(), $response->body()]);
            $this->assertNull($response->header('Retry-After'));
        }
        try {
            new BridgeRefusal('teapot');
            $this->fail('an unknown kind must be refused');
        } catch (LogicException $e) {
            $this->assertStringNotContainsString('teapot', $e->getMessage(), 'the message does not echo the value');
        }
    }

    public function testEvery503CarriesRetryAfterAndNoOtherAnswerDoes(): void
    {
        $refused = $this->call('refuse', ['unavailable']);
        $this->assertSame([503, (string) HttpEndpoint::DEFAULT_RETRY_AFTER], [$refused->status(), $refused->header('Retry-After')]);

        $down = $this->createStub(NonceStoreInterface::class);
        $down->method('claim')->willThrowException(new NonceStoreException('down'));
        $GLOBALS['r1_endpoint'] = new HttpEndpoint(new HttpVerifier([$this->key], $down), retryAfterSeconds: 30);
        $storeDown = $this->call('put', ['n', 't']);
        $this->assertSame([503, '{"ok":false,"error":"unavailable"}', '30'], [$storeDown->status(), $storeDown->body(), $storeDown->header('Retry-After')]);

        $this->mount();
        foreach ([$this->call('put', ['n', 't']), $this->call('refuse', ['conflict']), $this->call('wipe', ['x'])] as $other) {
            $this->assertNotSame(503, $other->status());
            $this->assertNull($other->header('Retry-After'));
        }
    }

    public function testAResultOverTheResponseCapIsRefusedWholeAfterTheCommandRan(): void
    {
        $this->mount(maxResponseBytes: 1024);
        $envelope = \strlen('{"ok":true,"data":""}');

        $fits = $this->call('big', [1024 - $envelope]);
        $over = $this->call('big', [1024 - $envelope + 1]);

        $this->assertSame([200, 1024], [$fits->status(), \strlen($fits->body())], 'exactly the cap is accepted');
        $this->assertSame([500, '{"ok":false,"error":"result_too_large"}'], [$over->status(), $over->body()], 'never cut');
        $this->assertSame(['big', 'big'], $GLOBALS['r1_ran'], 'the over-cap command did run');
        $this->assertSame([BridgeRejection::RESULT_TOO_LARGE], $GLOBALS['r1_rejected']);
    }

    public function testTheDefaultResponseCapIsOneMebibyte(): void
    {
        $envelope = \strlen('{"ok":true,"data":""}');

        $this->assertSame(200, $this->call('big', [HttpEndpoint::DEFAULT_MAX_RESPONSE - $envelope])->status());
        $this->assertSame(500, $this->call('big', [HttpEndpoint::DEFAULT_MAX_RESPONSE - $envelope + 1])->status());
    }

    public function testEveryAnswerStatesItsContentLength(): void
    {
        $answers = [
            $this->call('put', ['n', 't']),
            $this->call('refuse', ['not_found']),
            $this->call('boom', []),
            $this->call('missing', []),
            $this->post(['Content-Type' => 'application/json'], '{}'),
            (new Client(['/' => self::DIST], 'bridge.example.test'))->request('GET', HttpEndpoint::DEFAULT_PATH),
        ];
        foreach ($answers as $response) {
            $this->assertSame((string) \strlen($response->body()), $response->header('Content-Length'), $response->body());
        }
    }

    public function testResponseCapAndRetryAfterAreChecked(): void
    {
        $verifier = new HttpVerifier([$this->key], new ArrayNonceStore());
        foreach ([
            'cap under 1 KiB' => ['maxResponseBytes' => 1023],
            'cap over 16 MiB' => ['maxResponseBytes' => HttpEndpoint::MAX_RESPONSE_LIMIT + 1],
            'Retry-After 0' => ['retryAfterSeconds' => 0],
            'Retry-After over an hour' => ['retryAfterSeconds' => 3601],
        ] as $label => $options) {
            try {
                new HttpEndpoint($verifier, ...$options);
                $this->fail("{$label} must be refused");
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function mount(?Closure $onReject = null, int $maxResponseBytes = HttpEndpoint::DEFAULT_MAX_RESPONSE): void
    {
        $GLOBALS['r1_endpoint'] = new HttpEndpoint(
            new HttpVerifier([$this->key], new ArrayNonceStore()),
            onReject: $onReject ?? static function (BridgeRejection $r): void {
                $GLOBALS['r1_rejected'][] = $r->reason;
            },
            maxResponseBytes: $maxResponseBytes,
        );
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private function call(string $command, array $args): TestResponse
    {
        $body = HttpSigner::body('acme/notes', $command, $args);

        return $this->post(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body), $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function post(array $headers, string $body): TestResponse
    {
        return (new Client(['/' => self::DIST], 'bridge.example.test'))->request('POST', HttpEndpoint::DEFAULT_PATH, $headers, $body);
    }
}
