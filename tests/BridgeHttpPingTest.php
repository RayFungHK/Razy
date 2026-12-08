<?php

/**
 * R1b: the built-in signed ping. `{"module": "razy", "command": "ping"}` needs no
 * module, is authenticated like any call (signature, clock window, nonce, key) and
 * answers the protocol and the verifier's clock. Every valid key may ping,
 * whatever its allow-list. Anything else under `razy` stays a bad body.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpSigner;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Bridge\NonceStore\NonceStoreException;
use Razy\Bridge\NonceStore\NonceStoreInterface;
use Razy\Http\Response;
use Razy\Testing\Client;

#[CoversClass(HttpEndpoint::class)]
final class BridgeHttpPingTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const PING = '{"module":"razy","command":"ping"}';

    private const DIST = 'r1b_bridge_http_ping';

    private BridgeKey $key;

    private ArrayNonceStore $store;

    private HttpEndpoint $endpoint;

    /** @var array<array-key, mixed> modules the endpoint looked up */
    private array $lookups = [];

    protected function setUp(): void
    {
        // an empty allow-list reaches no module command, and may still ping
        $this->key = new BridgeKey('k-ping', 'ping-test-secret-0123456789abcdef-xyz', 'prober', []);
        $this->store = new ArrayNonceStore();
        $this->endpoint = new HttpEndpoint(new HttpVerifier([$this->key], $this->store, 60, static fn (): int => self::NOW + 7));
    }

    public function testAnyValidKeyMayPingAndGetsTheProtocolAndTheServerClock(): void
    {
        $response = $this->send(self::PING);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('{"ok":true,"data":{"protocol":"RAZY-BRIDGE-HTTP-1","now":1800000007}}', $response->getBody());
        $this->assertSame((string) \strlen($response->getBody()), $response->getHeaders()['Content-Length']);
        $this->assertSame([], $this->lookups, 'no module is looked up');
        $this->assertSame(1, $this->store->count(), 'the nonce is used');
    }

    public function testEmptyArgsAreTheSamePing(): void
    {
        foreach (['{"module":"razy","command":"ping","args":[]}', '{"module":"razy","command":"ping","args":{}}'] as $i => $body) {
            $this->assertSame(200, $this->send($body, \str_repeat((string) $i, 32))->getStatus(), $body);
        }
    }

    public function testAPingIsAuthenticatedLikeAnyCall(): void
    {
        $headers = HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, self::PING, self::NOW, \str_repeat('a', 32));
        $this->assertSame(200, $this->handle($headers, self::PING)->getStatus());

        $replay = $this->handle($headers, self::PING);
        $stale = HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, self::PING, self::NOW - 120, \str_repeat('b', 32));
        $impostor = new BridgeKey('k-ping', \str_repeat('z', 32), 'prober', []);
        $forged = HttpSigner::headers($impostor, 'POST', HttpEndpoint::DEFAULT_PATH, self::PING, self::NOW, \str_repeat('c', 32));
        foreach (['replay' => $replay, 'clock skew' => $this->handle($stale, self::PING), 'wrong secret' => $this->handle($forged, self::PING)] as $label => $response) {
            $this->assertSame([401, '{"ok":false,"error":"unauthorized"}'], [$response->getStatus(), $response->getBody()], $label);
        }
        $unsigned = $this->handle(['Content-Type' => 'application/json'], self::PING);
        $this->assertSame(400, $unsigned->getStatus());
    }

    public function testAPingFailsClosedWhenTheNonceStoreIsDown(): void
    {
        $down = $this->createStub(NonceStoreInterface::class);
        $down->method('claim')->willThrowException(new NonceStoreException('down'));
        $this->endpoint = new HttpEndpoint(new HttpVerifier([$this->key], $down, 60, static fn (): int => self::NOW));

        $response = $this->send(self::PING);

        $this->assertSame([503, '{"ok":false,"error":"unavailable"}'], [$response->getStatus(), $response->getBody()]);
        $this->assertSame('2', $response->getHeaders()['Retry-After']);
    }

    public function testNothingElseUnderTheBuiltInNameIsACall(): void
    {
        foreach ([
            'args' => '{"module":"razy","command":"ping","args":[1]}',
            'null args' => '{"module":"razy","command":"ping","args":null}',
            'scalar args' => '{"module":"razy","command":"ping","args":0}',
            'other command' => '{"module":"razy","command":"status"}',
            'command case' => '{"module":"razy","command":"Ping"}',
            'module case' => '{"module":"Razy","command":"ping"}',
        ] as $label => $body) {
            $response = $this->send($body, \hash('crc32b', $label) . \str_repeat('n', 24));
            $this->assertSame([400, '{"ok":false,"error":"bad_body"}'], [$response->getStatus(), $response->getBody()], $label);
        }
    }

    public function testThePingAnswersThroughAMountedDist(): void
    {
        BridgeHttpFixture::make(self::DIST);
        $GLOBALS['r1_endpoint'] = new HttpEndpoint(new HttpVerifier([$this->key], new ArrayNonceStore()));
        $GLOBALS['r1_gate'] = [];
        try {
            $before = \time();
            $response = (new Client(['/' => self::DIST], 'bridge.example.test'))->request('POST', HttpEndpoint::DEFAULT_PATH, HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, self::PING), self::PING);

            $this->assertSame(200, $response->status());
            $this->assertSame('RAZY-BRIDGE-HTTP-1', $response->json()['data']['protocol']);
            $this->assertGreaterThanOrEqual($before, $response->json()['data']['now']);
            $this->assertSame([], $GLOBALS['r1_gate'], 'no module gate is asked');
        } finally {
            unset($GLOBALS['r1_endpoint'], $GLOBALS['r1_gate']);
            BridgeHttpFixture::remove(self::DIST);
        }
    }

    public function testTheProtocolVectorOfThePingIsAnsweredByTheEndpoint(): void
    {
        $fixture = \json_decode((string) \file_get_contents(__DIR__ . '/fixtures/bridge-http/vectors.json'), true, 32, \JSON_THROW_ON_ERROR);
        $vector = \array_values(\array_filter($fixture['sign'], static fn (array $v): bool => $v['name'] === 'built-in ping'))[0];
        $secret = \array_values(\array_filter($fixture['keys'], static fn (array $k): bool => $k['id'] === $vector['key']))[0]['secret_utf8'];
        $key = new BridgeKey($vector['key'], $secret, 'prober', []);
        $this->endpoint = new HttpEndpoint(new HttpVerifier([$key], new ArrayNonceStore(), 60, static fn (): int => $vector['timestamp']));
        $headers = HttpSigner::headers($key, 'POST', $vector['path'], $vector['body'], $vector['timestamp'], $vector['nonce']);

        $this->assertSame($vector['signature'], $headers[HttpVerifier::HEADER_SIGNATURE]);
        $response = $this->handle($headers, $vector['body']);
        $this->assertSame('{"ok":true,"data":{"protocol":"RAZY-BRIDGE-HTTP-1","now":' . $vector['timestamp'] . '}}', $response->getBody());
    }

    private function send(string $body, ?string $nonce = null): Response
    {
        return $this->handle(HttpSigner::headers($this->key, 'POST', HttpEndpoint::DEFAULT_PATH, $body, self::NOW, $nonce ?? \str_repeat('a', 32)), $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function handle(array $headers, string $body): Response
    {
        return $this->endpoint->handle('POST', HttpEndpoint::DEFAULT_PATH, $headers, $body, function (string $code): null {
            $this->lookups[] = $code;

            return null;
        });
    }
}
