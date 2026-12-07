<?php

/**
 * R1: the verifier reads its clock before the checks and again after the nonce claim.
 * A verifier that stalls between the two (a store lock, a pause) refuses a timestamp
 * that has left the window, even when the claim succeeded because an earlier claim of
 * the same nonce had already expired. A caller that passes a fixed `now` gets that
 * time for every check.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\BridgeRejection;
use Razy\Bridge\HttpSigner;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;

#[CoversClass(HttpVerifier::class)]
final class BridgeHttpVerifierClockTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const PATH = '/_razy/bridge';

    public function testAStallAfterTheChecksRefusesTheRequestAndKeepsTheNonceUsed(): void
    {
        $ticks = [self::NOW, self::NOW + 200];   // read before the checks, read after the claim
        $store = new ArrayNonceStore();
        $verifier = new HttpVerifier([$this->key()], $store, 60, static function () use (&$ticks): int {
            return \array_shift($ticks) ?? self::NOW + 200;
        });
        [$headers, $body] = $this->signed();

        try {
            $verifier->verify('POST', self::PATH, $headers, $body);
            $this->fail('a stalled verifier must not accept the request');
        } catch (BridgeRejection $e) {
            $this->assertSame(BridgeRejection::SKEW, $e->reason);
        }
        $this->assertSame([], $ticks, 'the clock was read twice');
        $this->assertSame(1, $store->count(), 'the nonce stays used');
    }

    public function testASteadyClockAccepts(): void
    {
        $verifier = new HttpVerifier([$this->key()], new ArrayNonceStore(), 60, static fn (): int => self::NOW + 60);
        [$headers, $body] = $this->signed();

        $this->assertSame('k-a', $verifier->verify('POST', self::PATH, $headers, $body)->id);
    }

    public function testAFixedNowIsUsedForEveryCheck(): void
    {
        $verifier = new HttpVerifier([$this->key()], new ArrayNonceStore(), 60, static fn (): int => self::NOW + 999);
        [$headers, $body] = $this->signed();

        $this->assertSame('k-a', $verifier->verify('POST', self::PATH, $headers, $body, self::NOW)->id);
    }

    private function key(): BridgeKey
    {
        return new BridgeKey('k-a', 'clock-test-secret-0123456789abcdef', 'worker', ['acme/notes:*']);
    }

    /**
     * @return array{0: array<string, string>, 1: string}
     */
    private function signed(): array
    {
        $body = HttpSigner::body('acme/notes', 'put', ['x']);

        return [HttpSigner::headers($this->key(), 'POST', self::PATH, $body, self::NOW, \str_repeat('c', 32)), $body];
    }
}
