<?php

/**
 * R1: a bridge key's allow-list, and its secret never leaving the object
 * (dumps, casts, JSON, serialization, clones).
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;

#[CoversClass(BridgeKey::class)]
final class BridgeKeyTest extends TestCase
{
    private const SECRET_A = 'unit-test-secret-a-0123456789abcdef';

    public function testAllowListIsPerKeyAndExact(): void
    {
        $key = new BridgeKey('k', self::SECRET_A, 'worker', ['acme/notes:put', 'acme/outbox:*']);

        $this->assertTrue($key->allows('acme/notes', 'put'));
        $this->assertFalse($key->allows('acme/notes', 'get'));
        $this->assertFalse($key->allows('acme/notes', 'PUT'));
        $this->assertTrue($key->allows('acme/outbox', 'since'));
        $this->assertFalse($key->allows('acme/outboxes', 'since'));
        $this->assertFalse((new BridgeKey('k', self::SECRET_A, 'worker', []))->allows('acme/notes', 'put'));
    }

    public function testSecretNeverLeavesTheKey(): void
    {
        $key = new BridgeKey('k-a', self::SECRET_A, 'worker', ['acme/notes:*']);

        $this->assertStringNotContainsString(self::SECRET_A, \print_r($key, true));
        \ob_start();
        \var_dump($key);
        $this->assertStringNotContainsString(self::SECRET_A, (string) \ob_get_clean());
        $this->assertStringNotContainsString(self::SECRET_A, \var_export($key, true));
        $this->assertStringNotContainsString(self::SECRET_A, \var_export(new HttpVerifier([$key], new ArrayNonceStore()), true));
        $this->assertStringNotContainsString(self::SECRET_A, \serialize((array) $key));
        $this->assertStringNotContainsString(self::SECRET_A, (string) \json_encode($key));
        foreach ([
            'serialize' => fn () => \serialize($key),
            'unserialize' => fn () => \unserialize('O:21:"Razy\Bridge\BridgeKey":0:{}'),
            'clone' => fn () => clone $key,
        ] as $label => $call) {
            try {
                $call();
                $this->fail("{$label} must throw");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
