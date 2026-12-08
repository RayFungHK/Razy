<?php

/**
 * R1c: the HTTP bridge signs its answers. Every answer given after the verifier
 * accepted the request carries X-Razy-Bridge-Response-Signature, an HMAC under
 * the request's key of `RAZY-BRIDGE-HTTP-1-RESPONSE`, the key id, the request's
 * nonce and signature, the status and the body hash; every answer before that
 * (no key proved, a replay, a stall, the nonce store down) carries none. The
 * signature binds the status, the exact body bytes and the one request answered.
 * The response vectors in tests/fixtures/bridge-http/vectors.json come from the
 * independent Python reference in docs/bridge-http.md.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\BridgeRefusal;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpSigner;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Bridge\NonceStore\NonceStoreException;
use Razy\Bridge\NonceStore\NonceStoreInterface;
use Razy\Bridge\ResponseSignature;
use Razy\Error\ErrorRenderer;
use Razy\Error\ErrorReporter;
use Razy\Http\Response;
use Razy\Logger;
use Razy\Testing\Client;
use Razy\Testing\TestResponse;

#[CoversClass(HttpEndpoint::class)]
#[CoversClass(HttpVerifier::class)]
#[CoversClass(ResponseSignature::class)]
final class BridgeHttpResponseSignatureTest extends TestCase
{
    private const DIST = 'r1c_bridge_http_response_signature';

    private const NOW = 1_800_000_000;

    private const SECRET_A = 'answer-test-secret-a-0123456789abcdef';

    private const SECRET_B = 'answer-test-secret-b-0123456789abcdef';

    private const HEADER = 'X-Razy-Bridge-Response-Signature';

    private BridgeKey $keyA;

    private BridgeKey $keyB;

    /** @var resource */
    private $stderr;

    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->keyA = new BridgeKey('k-a', self::SECRET_A, 'worker-a', ['acme/notes:*']);
        $this->keyB = new BridgeKey('k-b', self::SECRET_B, 'worker-b', ['acme/notes:put']);
        $GLOBALS['r1_ran'] = [];
        $GLOBALS['r1_gate'] = [];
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
        unset($GLOBALS['r1_ran'], $GLOBALS['r1_gate'], $GLOBALS['r1_endpoint']);
        BridgeHttpFixture::remove(self::DIST);
    }

    /**
     * The signature as docs/bridge-http.md spells it, built here by hand (not through HttpVerifier).
     */
    private static function expected(string $secret, string $keyId, string $nonce, string $requestSignature, int $status, string $body): string
    {
        $text = "RAZY-BRIDGE-HTTP-1-RESPONSE\n{$keyId}\n{$nonce}\n{$requestSignature}\n{$status}\n" . \hash('sha256', $body);

        return \hash_hmac('sha256', $text, $secret);
    }

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return \json_decode((string) \file_get_contents(__DIR__ . '/fixtures/bridge-http/vectors.json'), true, 32, \JSON_THROW_ON_ERROR);
    }

    public function testEveryAnswerAfterTheRequestWasAcceptedIsSigned(): void
    {
        $cases = [
            'result' => [$this->keyA, $this->body('put', ['n', 't']), 200, '{"ok":true,"data":{"stored":"n:t"}}'],
            'ping' => [$this->keyB, '{"module":"razy","command":"ping"}', 200, null],
            'output of a serializer dropped' => [$this->keyA, $this->body('jsprint', []), 200, '{"ok":true,"data":1}'],
            'bad_body' => [$this->keyA, '{"module":"../notes","command":"put"}', 400, '{"ok":false,"error":"bad_body"}'],
            'forbidden by the key allow-list' => [$this->keyB, $this->body('boom', []), 403, '{"ok":false,"error":"forbidden"}'],
            'forbidden by the module gate' => [$this->keyA, $this->body('locked', []), 403, '{"ok":false,"error":"forbidden"}'],
            'unknown_command' => [$this->keyA, $this->body('missing', []), 404, '{"ok":false,"error":"unknown_command"}'],
            'refusal from the gate' => [$this->keyA, $this->body('gaterefuse', []), 409, '{"ok":false,"error":"refused","kind":"conflict"}'],
            'command_failed' => [$this->keyA, $this->body('boom', []), 500, '{"ok":false,"error":"command_failed"}'],
            'command_failed after a throwing __onError()' => [$this->keyA, $this->body('hookboom', []), 500, '{"ok":false,"error":"command_failed"}'],
            'command_failed from a serializer' => [$this->keyA, $this->body('jsthrow', []), 500, '{"ok":false,"error":"command_failed"}'],
            'refusal without a kind' => [$this->keyA, $this->body('refusebare', []), 500, '{"ok":false,"error":"command_failed"}'],
            'unencodable_result' => [$this->keyA, $this->body('nan', []), 500, '{"ok":false,"error":"unencodable_result"}'],
        ];
        foreach (\array_keys(BridgeRefusal::STATUS) as $kind) {
            $cases["refused {$kind}"] = [$this->keyA, $this->body('refuse', [$kind]), BridgeRefusal::STATUS[$kind], '{"ok":false,"error":"refused","kind":"' . $kind . '"}'];
        }

        foreach ($cases as $label => [$key, $body, $status, $answer]) {
            $secret = $key === $this->keyA ? self::SECRET_A : self::SECRET_B;
            [$request, $response] = $this->exchange($key, $body);

            $this->assertSame($status, $response->status(), $label);
            if ($answer !== null) {
                $this->assertSame($answer, $response->body(), $label);
            }
            $this->assertSame((string) \strlen($response->body()), $response->header('Content-Length'), $label);
            $this->assertSame(
                self::expected($secret, $key->id, $request[HttpVerifier::HEADER_NONCE], $request[HttpVerifier::HEADER_SIGNATURE], $status, $response->body()),
                $response->header(self::HEADER),
                $label,
            );
            $this->assertTrue(ResponseSignature::verify($key, $request, $response->status(), $response->body(), $response->header(self::HEADER)), $label);
        }
    }

    public function testAnswersBeforeTheRequestWasAcceptedCarryNoSignature(): void
    {
        $body = $this->body('put', ['n', 't']);
        $signed = static fn (BridgeKey $key, int $ts = self::NOW, ?string $nonce = null): array => HttpSigner::headers($key, 'POST', HttpEndpoint::DEFAULT_PATH, $body, $ts, $nonce ?? \bin2hex(\random_bytes(16)));
        $endpoint = $this->endpoint(new ArrayNonceStore());
        $replayed = $signed($this->keyA, nonce: \str_repeat('r', 32));
        $first = $this->handle($endpoint, $replayed, $body);
        $this->assertSame(404, $first->getStatus(), 'handle() finds no module here, so a valid call ends at the lookup');
        $this->assertArrayHasKey(self::HEADER, $first->getHeaders(), 'the first use is answered, and signed');

        $storeDown = $this->createStub(NonceStoreInterface::class);
        $storeDown->method('claim')->willThrowException(new NonceStoreException('down'));
        $ticks = [self::NOW, self::NOW + 200];   // the clock is read before the checks and again after the claim
        $stalled = new HttpEndpoint(new HttpVerifier([$this->keyA], new ArrayNonceStore(), 60, static function () use (&$ticks): int {
            return \array_shift($ticks) ?? self::NOW + 200;
        }));
        $cases = [
            'method' => [405, $this->handle($endpoint, $signed($this->keyA), $body, 'GET')],
            'query string' => [400, $this->handle($endpoint, $signed($this->keyA), $body, 'POST', '?x=1')],
            'media type' => [415, $this->handle($endpoint, ['Content-Type' => 'text/plain'] + $signed($this->keyA), $body)],
            'body too large' => [413, $this->handle(new HttpEndpoint(new HttpVerifier([$this->keyA], new ArrayNonceStore()), maxBodyBytes: 8), $signed($this->keyA), $body)],
            'no signature headers' => [400, $this->handle($endpoint, ['Content-Type' => 'application/json'], $body)],
            'unknown key' => [401, $this->handle($endpoint, $signed(new BridgeKey('k-gone', self::SECRET_A, 'w', [])), $body)],
            'bad signature' => [401, $this->handle($endpoint, $signed(new BridgeKey('k-a', \str_repeat('z', 32), 'w', [])), $body)],
            'timestamp out of the window' => [401, $this->handle($endpoint, $signed($this->keyA, self::NOW - 61), $body)],
            'replay of an answered request' => [401, $this->handle($endpoint, $replayed, $body)],
            'stall past the window after the claim' => [401, $this->handle($stalled, $signed($this->keyA), $body)],
            'nonce store down' => [503, $this->handle($this->endpoint($storeDown), $signed($this->keyA), $body)],
        ];
        foreach ($cases as $label => [$status, $response]) {
            $this->assertSame($status, $response->getStatus(), $label);
            $this->assertArrayNotHasKey(self::HEADER, $response->getHeaders(), $label);
        }

        $dist = (new Client(['/' => self::DIST], 'bridge.example.test'))->request('GET', HttpEndpoint::DEFAULT_PATH);
        $this->assertSame([405, null], [$dist->status(), $dist->header(self::HEADER)], 'through a mounted dist too');
    }

    public function testTheSignatureBindsTheStatusTheBodyAndTheRequest(): void
    {
        [$requestA, $answerA] = $this->exchange($this->keyA, $this->body('put', ['a', 'x']));
        [$requestB] = $this->exchange($this->keyA, $this->body('put', ['b', 'x']));
        $sameNonce = HttpSigner::headers($this->keyA, 'POST', HttpEndpoint::DEFAULT_PATH, $this->body('put', ['c', 'x']), null, $requestA[HttpVerifier::HEADER_NONCE]);
        $status = $answerA->status();
        $body = $answerA->body();
        $signature = $answerA->header(self::HEADER);

        $this->assertTrue(ResponseSignature::verify($this->keyA, $requestA, $status, $body, $signature));
        foreach ([
            'status changed' => [$this->keyA, $requestA, 500, $body],
            'body changed by one byte' => [$this->keyA, $requestA, $status, \str_replace('a:x', 'b:x', $body)],
            'body with a byte added' => [$this->keyA, $requestA, $status, $body . "\n"],
            'answer of another request' => [$this->keyA, $requestB, $status, $body],
            'another request that reused the nonce' => [$this->keyA, $sameNonce, $status, $body],
            'same key id, another secret' => [new BridgeKey('k-a', \str_repeat('z', 32), 'w', []), $requestA, $status, $body],
        ] as $label => [$key, $request, $s, $b]) {
            $this->assertFalse(ResponseSignature::verify($key, $request, $s, $b, $signature), $label);
        }
        foreach (['missing' => null, 'upper case' => \strtoupper((string) $signature), 'trailing newline' => $signature . "\n", 'empty' => ''] as $label => $bad) {
            $this->assertFalse(ResponseSignature::verify($this->keyA, $requestA, $status, $body, $bad), $label);
        }
    }

    public function testARequestSignatureNeverVerifiesAsAnAnswer(): void
    {
        [$request, $answer] = $this->exchange($this->keyA, $this->body('put', ['n', 't']));
        $text = ResponseSignature::canonical('k-a', $request[HttpVerifier::HEADER_NONCE], $request[HttpVerifier::HEADER_SIGNATURE], 200, $answer->body());
        $requestText = HttpVerifier::canonical('POST', HttpEndpoint::DEFAULT_PATH, 'k-a', self::NOW, $request[HttpVerifier::HEADER_NONCE], '');

        $this->assertNotSame(HttpVerifier::VERSION, ResponseSignature::VERSION);
        $this->assertSame([ResponseSignature::VERSION, 6], [\explode("\n", $text)[0], \count(\explode("\n", $text))]);
        $this->assertSame([HttpVerifier::VERSION, 7], [\explode("\n", $requestText)[0], \count(\explode("\n", $requestText))]);
        $this->assertFalse(ResponseSignature::verify($this->keyA, $request, 200, $answer->body(), $request[HttpVerifier::HEADER_SIGNATURE]), 'the request signature is no answer signature');
        $underRequestLabel = \hash_hmac('sha256', HttpVerifier::VERSION . \substr($text, \strlen(ResponseSignature::VERSION)), self::SECRET_A);
        $this->assertNotSame($underRequestLabel, $answer->header(self::HEADER));
        $this->assertFalse(ResponseSignature::verify($this->keyA, $request, 200, $answer->body(), $underRequestLabel));
    }

    public function testRotationSignsWithTheKeyThatVerifiedTheRequest(): void
    {
        [$request, $answer] = $this->exchange($this->keyB, $this->body('put', ['n', 't']));

        $this->assertSame(200, $answer->status());
        $this->assertSame(self::expected(self::SECRET_B, 'k-b', $request[HttpVerifier::HEADER_NONCE], $request[HttpVerifier::HEADER_SIGNATURE], 200, $answer->body()), $answer->header(self::HEADER));
        $this->assertNotSame(self::expected(self::SECRET_A, 'k-b', $request[HttpVerifier::HEADER_NONCE], $request[HttpVerifier::HEADER_SIGNATURE], 200, $answer->body()), $answer->header(self::HEADER), 'not the other active key');
    }

    public function testTheOverCapAnswerIsSignedAsTheAnswerThatLeft(): void
    {
        $this->mount(maxResponseBytes: 1024);
        $envelope = \strlen('{"ok":true,"data":""}');

        [$atCap, $fits] = $this->exchange($this->keyA, $this->body('big', [1024 - $envelope]));
        $this->assertSame([200, 1024], [$fits->status(), \strlen($fits->body())], 'exactly the cap');
        $this->assertTrue(ResponseSignature::verify($this->keyA, $atCap, 200, $fits->body(), $fits->header(self::HEADER)));
        [$request, $over] = $this->exchange($this->keyA, $this->body('big', [1024 - $envelope + 1]));
        $refusedResult = '{"ok":true,"data":"' . \str_repeat('x', 1024 - $envelope + 1) . '"}';

        $this->assertSame([500, '{"ok":false,"error":"result_too_large"}'], [$over->status(), $over->body()]);
        $this->assertTrue(ResponseSignature::verify($this->keyA, $request, 500, $over->body(), $over->header(self::HEADER)));
        $this->assertFalse(ResponseSignature::verify($this->keyA, $request, 200, $refusedResult, $over->header(self::HEADER)), 'the refused 200 was never signed');
        $this->assertSame(['big', 'big'], $GLOBALS['r1_ran']);
    }

    public function testResponseVectorsSignTheSameInPhp(): void
    {
        $fixture = self::vectors();
        $keys = $this->vectorKeys($fixture);
        $this->assertCount(7, $fixture['response']);
        foreach ($fixture['response'] as $v) {
            $text = ResponseSignature::canonical($v['key'], $v['nonce'], $v['request_signature'], $v['status'], $v['body']);
            $this->assertSame($v['canonical'], $text, $v['name']);
            $this->assertSame($v['body_sha256'], \hash('sha256', $v['body']), $v['name']);
            $this->assertSame($v['signature'], $keys[$v['key']]->mac($text), $v['name']);
        }
    }

    public function testResponseVectorsAreJudgedTheSameInPhp(): void
    {
        $fixture = self::vectors();
        $keys = $this->vectorKeys($fixture);
        $this->assertCount(12, $fixture['response_verify']);
        foreach ($fixture['response_verify'] as $case) {
            $key = $keys[$case['request_headers'][HttpVerifier::HEADER_KEY]];
            $this->assertSame($case['expect'], ResponseSignature::verify($key, $case['request_headers'], $case['status'], $case['body'], $case['signature']), $case['name']);
        }
    }

    public function testThePingVectorIsAnsweredWithThePythonSignature(): void
    {
        $fixture = self::vectors();
        $request = \array_values(\array_filter($fixture['sign'], static fn (array $v): bool => $v['name'] === 'built-in ping'))[0];
        $answer = \array_values(\array_filter($fixture['response'], static fn (array $v): bool => $v['name'] === 'built-in ping'))[0];
        $key = $this->vectorKeys($fixture)[$request['key']];
        $endpoint = new HttpEndpoint(new HttpVerifier([$key], new ArrayNonceStore(), 60, static fn (): int => $request['timestamp']));

        $response = $this->handle($endpoint, HttpSigner::headers($key, 'POST', $request['path'], $request['body'], $request['timestamp'], $request['nonce']), $request['body']);

        $this->assertSame([$answer['status'], $answer['body']], [$response->getStatus(), $response->getBody()]);
        $this->assertSame($answer['signature'], $response->getHeaders()[self::HEADER] ?? null);
    }

    public function testTheAnswerCheckIsConstantTime(): void
    {
        $source = (string) \file_get_contents(\dirname(__DIR__) . '/src/library/Razy/Bridge/ResponseSignature.php');

        $this->assertStringContainsString('\hash_equals($expected, $signature)', $source);
        $this->assertDoesNotMatchRegularExpression('/\$signature\s*[!=]==?\s*\$expected|\$expected\s*[!=]==?|strcmp/', $source);
    }

    /**
     * @param array<string, mixed> $fixture
     *
     * @return array<string, BridgeKey>
     */
    private function vectorKeys(array $fixture): array
    {
        $keys = [];
        foreach ($fixture['keys'] as $k) {
            $keys[$k['id']] = new BridgeKey($k['id'], $k['secret_utf8'], $k['source'], []);
        }

        return $keys;
    }

    private function mount(int $maxResponseBytes = HttpEndpoint::DEFAULT_MAX_RESPONSE): void
    {
        $GLOBALS['r1_endpoint'] = new HttpEndpoint(new HttpVerifier([$this->keyA, $this->keyB], new ArrayNonceStore()), maxResponseBytes: $maxResponseBytes);
    }

    private function endpoint(NonceStoreInterface $store): HttpEndpoint
    {
        return new HttpEndpoint(new HttpVerifier([$this->keyA], $store, 60, static fn (): int => self::NOW));
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private function body(string $command, array $args): string
    {
        return HttpSigner::body('acme/notes', $command, $args);
    }

    /**
     * One signed call through the mounted dist.
     *
     * @return array{0: array<string, string>, 1: TestResponse} the request headers, the answer
     */
    private function exchange(BridgeKey $key, string $body): array
    {
        $headers = HttpSigner::headers($key, 'POST', HttpEndpoint::DEFAULT_PATH, $body);

        return [$headers, (new Client(['/' => self::DIST], 'bridge.example.test'))->request('POST', HttpEndpoint::DEFAULT_PATH, $headers, $body)];
    }

    /**
     * @param array<string, string> $headers
     */
    private function handle(HttpEndpoint $endpoint, array $headers, string $body, string $method = 'POST', string $query = ''): Response
    {
        return $endpoint->handle($method, HttpEndpoint::DEFAULT_PATH . $query, $headers, $body, static fn (): null => null);
    }
}
