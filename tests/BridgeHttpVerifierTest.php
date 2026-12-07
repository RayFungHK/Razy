<?php

/**
 * R1: the HTTP bridge verifier.
 *
 * Every refusal is asserted by its reason, and a refused request must leave the
 * nonce store untouched unless its signature was valid (an unsigned caller
 * cannot fill the store). The protocol vectors in
 * tests/fixtures/bridge-http/vectors.json were produced by an independent
 * Python implementation (docs/bridge-http.md); PHP must sign and judge them
 * byte for byte the same.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\BridgeRejection;
use Razy\Bridge\HttpSigner;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Bridge\NonceStore\NonceStoreException;
use Razy\Bridge\NonceStore\NonceStoreInterface;
use Razy\Exception\ConfigurationException;
use ReflectionProperty;

#[CoversClass(HttpVerifier::class)]
#[CoversClass(BridgeKey::class)]
#[CoversClass(HttpSigner::class)]
#[CoversClass(BridgeRejection::class)]
final class BridgeHttpVerifierTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const PATH = '/_razy/bridge';

    private const SECRET_A = 'unit-test-secret-a-0123456789abcdef';

    private const SECRET_B = 'unit-test-secret-b-0123456789abcdef';

    private ArrayNonceStore $store;

    protected function setUp(): void
    {
        $this->store = new ArrayNonceStore();
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> what was changed after signing */
    public static function tamperProvider(): iterable
    {
        yield 'one body byte' => ['body', '{"module":"acme/notes","command":"put","args":["x"]} ', ''];
        yield 'path' => ['path', '/_razy/bridge2', ''];
        yield 'method' => ['method', 'PUT', ''];
        yield 'timestamp' => ['header', HttpVerifier::HEADER_TIMESTAMP, (string) (self::NOW + 1)];
        yield 'nonce' => ['header', HttpVerifier::HEADER_NONCE, \str_repeat('b', 32)];
        yield 'key id (other valid key)' => ['header', HttpVerifier::HEADER_KEY, 'k-b'];
    }

    /** @return iterable<string, array{0: string, 1: string}> header => bad value */
    public static function malformedProvider(): iterable
    {
        yield 'newline after timestamp' => [HttpVerifier::HEADER_TIMESTAMP, self::NOW . "\n"];
        yield 'newline after nonce' => [HttpVerifier::HEADER_NONCE, \str_repeat('a', 32) . "\n"];
        yield 'newline after signature' => [HttpVerifier::HEADER_SIGNATURE, \str_repeat('a', 64) . "\n"];
        yield 'leading zero in timestamp' => [HttpVerifier::HEADER_TIMESTAMP, '0' . self::NOW];
        yield 'array instead of a string' => [HttpVerifier::HEADER_KEY, 'ARRAY'];
        yield 'newline in key id' => [HttpVerifier::HEADER_KEY, "k-a\nPOST"];
        yield 'negative timestamp' => [HttpVerifier::HEADER_TIMESTAMP, '-1'];
        yield 'short nonce' => [HttpVerifier::HEADER_NONCE, 'abc'];
        yield 'colon in nonce' => [HttpVerifier::HEADER_NONCE, \str_repeat('a', 20) . ':x'];
        yield 'upper-case signature' => [HttpVerifier::HEADER_SIGNATURE, \str_repeat('A', 64)];
        yield 'two signatures joined' => [HttpVerifier::HEADER_SIGNATURE, \str_repeat('a', 64) . ', ' . \str_repeat('a', 64)];
        yield 'missing signature' => [HttpVerifier::HEADER_SIGNATURE, ''];
    }

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return \json_decode((string) \file_get_contents(__DIR__ . '/fixtures/bridge-http/vectors.json'), true, 32, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $fixture
     *
     * @return array<string, BridgeKey>
     */
    private static function vectorKeys(array $fixture): array
    {
        $keys = [];
        foreach ($fixture['keys'] as $k) {
            $keys[$k['id']] = new BridgeKey($k['id'], $k['secret_utf8'], $k['source'], []);
        }

        return $keys;
    }

    public function testReplayIsRefusedOnASecondVerifierWhoseClockIsBehindOnATtlStore(): void
    {
        // a store that, like Redis SET NX EX, keeps an entry for (expiresAt - claimer's now) seconds of real time
        $store = new class() implements NonceStoreInterface {
            public int $real = 0;

            /** @var array<string, int> */
            private array $until = [];

            public function claim(string $id, int $expiresAt, int $now): bool
            {
                if (($this->until[$id] ?? 0) > $this->real) {
                    return false;
                }
                $this->until[$id] = $this->real + \max(1, $expiresAt - $now);

                return true;
            }
        };
        $hostA = new HttpVerifier([$this->keyA()], $store);   // clock 60 s ahead of real time (the skew)
        $hostB = new HttpVerifier([$this->keyA()], $store);   // clock on real time
        [$headers, $body] = $this->signed();
        $store->real = self::NOW;
        $this->assertSame('k-a', $hostA->verify('POST', self::PATH, $headers, $body, self::NOW + 60)->id, 'A sees the request 60 s old');

        for ($t = self::NOW; $t <= self::NOW + 200; ++$t) {
            $store->real = $t;
            try {
                $hostB->verify('POST', self::PATH, $headers, $body, $t);
                $this->fail("host B ran the replay at real time +{$t}");
            } catch (BridgeRejection $e) {
                $this->assertContains($e->reason, [BridgeRejection::REPLAY, BridgeRejection::SKEW]);
            }
        }
    }

    public function testUnknownKeyIdGoesThroughTheClockAndMacWorkOfAKnownOne(): void
    {
        $unknown = new BridgeKey('k-old', self::SECRET_A, 'worker', []);
        [$headers, $body] = $this->signed($unknown);

        // same order of checks as a known key: a stale request is refused for its clock first
        $this->assertRejected(BridgeRejection::SKEW, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW + 61));
        $this->assertRejected(BridgeRejection::UNKNOWN_KEY, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW));

        // even a signature made with the throwaway key itself does not let an unknown key id in
        $verifier = $this->verifier();
        $decoy = (new ReflectionProperty(HttpVerifier::class, 'decoy'))->getValue($verifier);
        $this->assertInstanceOf(BridgeKey::class, $decoy);
        $headers[HttpVerifier::HEADER_SIGNATURE] = $decoy->mac(HttpVerifier::canonical('POST', self::PATH, 'k-old', self::NOW, \str_repeat('a', 32), $body));
        $this->assertRejected(BridgeRejection::UNKNOWN_KEY, fn () => $verifier->verify('POST', self::PATH, $headers, $body, self::NOW));
        $this->assertSame(0, $this->store->count());
    }

    public function testValidRequestReturnsItsKeyAndUsesTheNonce(): void
    {
        [$headers, $body] = $this->signed();

        $key = $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW);

        $this->assertSame('k-a', $key->id);
        $this->assertSame('worker', $key->source);
        $this->assertSame(1, $this->store->count());
    }

    public function testReplayInsideTheWindowIsRefused(): void
    {
        [$headers, $body] = $this->signed();
        $verifier = $this->verifier();
        $verifier->verify('POST', self::PATH, $headers, $body, self::NOW);

        $this->assertRejected(BridgeRejection::REPLAY, fn () => $verifier->verify('POST', self::PATH, $headers, $body, self::NOW + 30));
    }

    public function testExpiredAndFutureTimestampsAreRefused(): void
    {
        [$headers, $body] = $this->signed();

        $this->assertRejected(BridgeRejection::SKEW, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW + 61));
        $this->assertRejected(BridgeRejection::SKEW, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW - 61));
        $this->assertSame(0, $this->store->count(), 'a stale request records no nonce');
        $this->assertSame('k-a', $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW + 60)->id, 'the window edge is inside');
    }

    public function testNonceOutlivesTheWindowSoAReplayCanNeverBeFresh(): void
    {
        $store = $this->createMock(NonceStoreInterface::class);
        $store->expects($this->once())->method('claim')
            ->with('k-a:' . \str_repeat('a', 32), self::NOW + 2 * 60 + 1, self::NOW + 10)
            ->willReturn(true);
        [$headers, $body] = $this->signed();

        (new HttpVerifier([$this->keyA()], $store))->verify('POST', self::PATH, $headers, $body, self::NOW + 10);
    }

    #[DataProvider('tamperProvider')]
    public function testAnyChangeAfterSigningBreaksTheSignature(string $part, string $value, string $headerValue): void
    {
        [$headers, $body] = $this->signed();
        $method = 'POST';
        $path = self::PATH;
        match ($part) {
            'body' => $body = $value,
            'path' => $path = $value,
            'method' => $method = $value,
            default => $headers[$value] = $headerValue,
        };

        $this->assertRejected(BridgeRejection::SIGNATURE, fn () => $this->verifier()->verify($method, $path, $headers, $body, self::NOW));
        $this->assertSame(0, $this->store->count(), 'a bad signature records no nonce');
    }

    public function testWrongSecretAndUnknownKeyAreRefused(): void
    {
        $impostor = new BridgeKey('k-a', 'attacker-guess-0123456789abcdef-xyz', 'worker', []);
        [$headers, $body] = $this->signed($impostor);
        $this->assertRejected(BridgeRejection::SIGNATURE, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW));

        $unknown = new BridgeKey('k-old', self::SECRET_A, 'worker', []);
        [$headers, $body] = $this->signed($unknown);
        $this->assertRejected(BridgeRejection::UNKNOWN_KEY, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW));
    }

    public function testTwoActiveKeysRotate(): void
    {
        $both = new HttpVerifier([$this->keyA(), $this->keyB()], $this->store);
        [$headersA, $bodyA] = $this->signed($this->keyA());
        [$headersB, $bodyB] = $this->signed($this->keyB(), \str_repeat('c', 32));

        $this->assertSame('k-a', $both->verify('POST', self::PATH, $headersA, $bodyA, self::NOW)->id);
        $this->assertSame('k-b', $both->verify('POST', self::PATH, $headersB, $bodyB, self::NOW)->id);

        // the old key is retired: its requests stop working, the new key goes on
        $retired = new HttpVerifier([$this->keyB()], new ArrayNonceStore());
        $this->assertRejected(BridgeRejection::UNKNOWN_KEY, fn () => $retired->verify('POST', self::PATH, $headersA, $bodyA, self::NOW));
        [$headersB2, $bodyB2] = $this->signed($this->keyB(), \str_repeat('d', 32));
        $this->assertSame('k-b', $retired->verify('POST', self::PATH, $headersB2, $bodyB2, self::NOW)->id);
    }

    #[DataProvider('malformedProvider')]
    public function testHeadersOutsideTheirPatternAreRefusedBeforeAnyKeyWork(string $header, string $value): void
    {
        [$headers, $body] = $this->signed();
        $headers[$header] = $value === 'ARRAY' ? ['k-a'] : $value;
        if ($value === '') {
            unset($headers[$header]);
        }

        $this->assertRejected(BridgeRejection::MALFORMED, fn () => $this->verifier()->verify('POST', self::PATH, $headers, $body, self::NOW));
    }

    public function testPathWithControlOrSpaceCharactersIsRefused(): void
    {
        [$headers, $body] = $this->signed();

        $this->assertRejected(BridgeRejection::MALFORMED, fn () => $this->verifier()->verify('POST', "/_razy/bridge\nx", $headers, $body, self::NOW));
        $this->assertRejected(BridgeRejection::MALFORMED, fn () => $this->verifier()->verify('POST', '/_razy/ bridge', $headers, $body, self::NOW));
        $this->assertRejected(BridgeRejection::MALFORMED, fn () => $this->verifier()->verify('POST', self::PATH . "\n", $headers, $body, self::NOW));
    }

    public function testStoreThatCannotAnswerFailsClosed(): void
    {
        $store = $this->createStub(NonceStoreInterface::class);
        $store->method('claim')->willThrowException(new NonceStoreException('down'));
        [$headers, $body] = $this->signed();

        $this->assertRejected(BridgeRejection::STORE, fn () => (new HttpVerifier([$this->keyA()], $store))->verify('POST', self::PATH, $headers, $body, self::NOW));
    }

    public function testSignatureIsComparedInConstantTime(): void
    {
        $source = (string) \file_get_contents(\dirname(__DIR__) . '/src/library/Razy/Bridge/HttpVerifier.php');

        $this->assertStringContainsString('\hash_equals($expected, $signature)', $source);
        $this->assertDoesNotMatchRegularExpression('/\$signature\s*[!=]==?|[!=]==?\s*\$signature|strcmp/', $source);
    }

    public function testVerifierConfigurationIsChecked(): void
    {
        foreach ([
            'no key' => fn () => new HttpVerifier([], $this->store),
            'repeated id' => fn () => new HttpVerifier([$this->keyA(), $this->keyA()], $this->store),
            'skew 0' => fn () => new HttpVerifier([$this->keyA()], $this->store, 0),
            'skew 301' => fn () => new HttpVerifier([$this->keyA()], $this->store, 301),
            'short secret' => fn () => new BridgeKey('k', \str_repeat('x', 31), 'worker', []),
            'bad id' => fn () => new BridgeKey("k\n", self::SECRET_A, 'worker', []),
            'bad source' => fn () => new BridgeKey('k', self::SECRET_A, 'a b', []),
            'global wildcard' => fn () => new BridgeKey('k', self::SECRET_A, 'worker', ['*:*']),
            'not a string' => fn () => new BridgeKey('k', self::SECRET_A, 'worker', [1]),
        ] as $label => $build) {
            try {
                $build();
                $this->fail("{$label} must be refused");
            } catch (ConfigurationException $e) {
                $this->assertStringNotContainsString(self::SECRET_A, $e->getMessage());
            }
        }
    }

    public function testRejectionHidesWhichAuthenticationCheckFailed(): void
    {
        foreach ([BridgeRejection::UNKNOWN_KEY, BridgeRejection::SKEW, BridgeRejection::SIGNATURE, BridgeRejection::REPLAY] as $reason) {
            $rejection = new BridgeRejection($reason);
            $this->assertSame([401, 'unauthorized'], [$rejection->httpStatus(), $rejection->publicError()]);
        }
        $this->assertSame([403, 'forbidden'], [(new BridgeRejection(BridgeRejection::NOT_ALLOWED))->httpStatus(), (new BridgeRejection(BridgeRejection::DENIED))->publicError()]);
    }

    public function testProtocolVectorsSignTheSameInPhp(): void
    {
        $fixture = self::vectors();
        $keys = self::vectorKeys($fixture);
        foreach ($fixture['sign'] as $v) {
            $canonical = HttpVerifier::canonical($v['method'], $v['path'], $v['key'], $v['timestamp'], $v['nonce'], $v['body']);
            $this->assertSame($v['canonical'], $canonical, $v['name']);
            $this->assertSame($v['body_sha256'], \hash('sha256', $v['body']), $v['name']);
            $headers = HttpSigner::headers($keys[$v['key']], $v['method'], $v['path'], $v['body'], $v['timestamp'], $v['nonce']);
            $this->assertSame($v['signature'], $headers[HttpVerifier::HEADER_SIGNATURE], $v['name']);
        }
    }

    public function testProtocolVectorsAreJudgedTheSameInPhp(): void
    {
        $fixture = self::vectors();
        $keys = \array_values(self::vectorKeys($fixture));
        foreach ($fixture['verify'] as $case) {
            $verifier = new HttpVerifier($keys, new ArrayNonceStore(), $fixture['skew_seconds']);
            $got = [];
            foreach ($case['requests'] as $r) {
                try {
                    $got[] = $verifier->verify($r['method'], $r['path'], $r['headers'], $r['body'], $case['now'])->id;
                } catch (BridgeRejection $e) {
                    $got[] = $e->reason;
                }
            }
            $this->assertSame($case['expect'], $got, $case['name']);
        }
    }

    private function verifier(): HttpVerifier
    {
        return new HttpVerifier([$this->keyA(), $this->keyB()], $this->store);
    }

    private function keyA(): BridgeKey
    {
        return new BridgeKey('k-a', self::SECRET_A, 'worker', ['acme/notes:*']);
    }

    private function keyB(): BridgeKey
    {
        return new BridgeKey('k-b', self::SECRET_B, 'worker', ['acme/notes:*']);
    }

    /**
     * @return array{0: array<string, string>, 1: string}
     */
    private function signed(?BridgeKey $key = null, ?string $nonce = null): array
    {
        $body = HttpSigner::body('acme/notes', 'put', ['x']);

        return [HttpSigner::headers($key ?? $this->keyA(), 'POST', self::PATH, $body, self::NOW, $nonce ?? \str_repeat('a', 32)), $body];
    }

    private function assertRejected(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail("expected a {$reason} rejection");
        } catch (BridgeRejection $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString(self::SECRET_A, $e->getMessage());
        }
    }
}
