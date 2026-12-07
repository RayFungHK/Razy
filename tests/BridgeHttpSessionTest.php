<?php

/**
 * R1: the dist starts no PHP session on the HTTP bridge path, and the mark follows
 * the mount. Each case runs in a child PHP process with WEB_MODE on, so the real
 * setSession() / session_start() decides (the in-process test client never starts one).
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Distributor;
use Razy\Http\RequestResolver;

#[CoversClass(Distributor::class)]
#[CoversClass(RequestResolver::class)]
final class BridgeHttpSessionTest extends TestCase
{
    private const DIST = 'r1_bridge_session_fixture';

    private string $sessions;

    protected function setUp(): void
    {
        BridgeHttpFixture::make(self::DIST);
        $this->sessions = \sys_get_temp_dir() . '/razy-r1-sess-' . \bin2hex(\random_bytes(4));
        \mkdir($this->sessions, 0o700);
    }

    protected function tearDown(): void
    {
        BridgeHttpFixture::remove(self::DIST);
        BridgeHttpFixture::removeDir($this->sessions);
    }

    public function testTheBridgePathStartsNoSessionAndOtherPathsDo(): void
    {
        $this->assertSame(\PHP_SESSION_NONE, $this->sessionAfter('/_razy/bridge'));
        $this->assertSame(\PHP_SESSION_NONE, $this->sessionAfter('/_razy/bridge/'));
        $this->assertSame([], \glob($this->sessions . '/sess_*') ?: [], 'no session file for the bridge');
        $this->assertSame(\PHP_SESSION_ACTIVE, $this->sessionAfter('/notes/hello/'));
        $this->assertSame(\PHP_SESSION_ACTIVE, $this->sessionAfter('/_razy/bridgex'));
    }

    public function testAMovedEndpointTakesItsMarkAlong(): void
    {
        $this->assertSame(\PHP_SESSION_ACTIVE, $this->sessionAfter('/old/bridge', true), 'the old mount is gone, so a session starts');
        $this->assertSame(\PHP_SESSION_NONE, $this->sessionAfter('/_razy/bridge', true));
    }

    private function sessionAfter(string $path, bool $remount = false): int
    {
        $cmd = [\PHP_BINARY, __DIR__ . '/fixtures/bridge-http/session-probe.php', self::DIST, $path, $remount ? '1' : '0', $this->sessions];
        $proc = \proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \proc_close($proc);
        $lines = \explode("\n", \trim($out));
        $last = \json_decode((string) \end($lines), true);
        $this->assertIsArray($last, "probe output for {$path}: {$out}{$err}");

        return (int) $last['status'];
    }
}
