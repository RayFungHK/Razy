<?php

declare(strict_types=1);

namespace Razy\Tests;

use CurlHandle;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Http\BoundedBodyWriter;
use Razy\Http\HttpClient;
use Razy\Http\HttpResponseTooLargeException;
use Razy\Http\HttpTransportException;

/**
 * HttpClient redirect and response-size controls, against two real local
 * servers: the origin and, on another port, the target a redirect points at.
 */
#[CoversClass(HttpClient::class)]
#[CoversClass(BoundedBodyWriter::class)]
#[CoversClass(HttpResponseTooLargeException::class)]
final class HttpClientTransferTest extends TestCase
{
    /** @var array<string, array{proc: resource, base: string, root: string}> */
    private static array $servers = [];

    /** @var list<string> */
    private array $files = [];

    public static function setUpBeforeClass(): void
    {
        foreach (['origin', 'target'] as $name) {
            $server = self::startServer($name);
            if ($server !== null) {
                self::$servers[$name] = $server;
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            \proc_terminate($server['proc']);
            \proc_close($server['proc']);
            foreach (\glob($server['root'] . '/*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($server['root']);
        }
        self::$servers = [];
    }

    protected function setUp(): void
    {
        if (\count(self::$servers) !== 2) {
            $this->markTestSkipped('Could not start the local php -S servers.');
        }

        foreach (self::$servers as $server) {
            @\unlink($server['root'] . '/hits.log');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @\unlink($file);
        }
        $this->files = [];
    }

    /** @return iterable<string, array{int}> */
    public static function redirectStatuses(): iterable
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            yield (string) $status => [$status];
        }
    }

    /** @return iterable<string, array{int}> */
    public static function uselessLimits(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    /** @return array{proc: resource, base: string, root: string}|null */
    private static function startServer(string $name): ?array
    {
        $probe = @\stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            return null;
        }
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
        \fclose($probe);

        $root = \sys_get_temp_dir() . '/rzhttp-' . $name . '-' . \bin2hex(\random_bytes(6));
        \mkdir($root);
        $cmd = [\PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root, __DIR__ . '/fixtures/http-transfer/router.php'];
        $proc = @\proc_open($cmd, [1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);
        if (!\is_resource($proc)) {
            return null;
        }

        for ($i = 0; $i < 50; ++$i) {
            $sock = @\fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($sock !== false) {
                \fclose($sock);

                return ['proc' => $proc, 'base' => 'http://127.0.0.1:' . $port, 'root' => $root];
            }
            \usleep(100000);
        }
        \proc_terminate($proc);
        \proc_close($proc);

        return null;
    }

    // ── Redirects ──────────────────────────────────────────────────

    public function testDefaultsAreUnchanged(): void
    {
        $client = HttpClient::create();

        $this->assertTrue($client->getFollowRedirects());
        $this->assertNull($client->getMaxResponseBytes());
    }

    public function testRedirectsAreFollowedByDefault(): void
    {
        $response = $this->client()->get($this->redirectUrl(302));

        $this->assertSame(200, $response->status());
        $this->assertSame('landed', $response->body());
        $this->assertCount(1, $this->hits('target'));
    }

    public function testDefaultStillStopsAfterTheRedirectCap(): void
    {
        $url = $this->url('origin', '/landed');
        for ($i = 0; $i <= HttpClient::MAX_REDIRECTS; ++$i) {
            $url = $this->url('origin', '/redirect?to=' . \rawurlencode($url));
        }

        try {
            $this->client()->get($url);
            $this->fail('The redirect cap did not apply.');
        } catch (HttpTransportException $e) {
            $this->assertSame(CURLE_TOO_MANY_REDIRECTS, $e->getCurlErrno());
        }
    }

    #[DataProvider('redirectStatuses')]
    public function testWithoutRedirectsReturnsThe3xxAndSendsNothingToTheTarget(int $status): void
    {
        $response = $this->client()
            ->withoutRedirects()
            ->asForm()
            ->withToken('t0k3n')
            ->post($this->redirectUrl($status), ['client_secret' => 's3cret']);

        $this->assertSame($status, $response->status());
        $this->assertTrue($response->redirect($status));
        $this->assertFalse($response->successful());
        $this->assertSame($this->url('target', '/landed'), $response->header('Location'));
        $this->assertSame([], $this->hits('target'));

        $sent = $this->hits('origin');
        $this->assertCount(1, $sent);
        $this->assertSame('Bearer t0k3n', $sent[0]['authorization']);
        $this->assertSame('client_secret=s3cret', $sent[0]['body']);
    }

    public function testWithoutRedirectsHoldsForSendAndSink(): void
    {
        $sink = $this->tempFile();

        $response = $this->client()->withoutRedirects()->send('GET', $this->redirectUrl(302, 4), ['sink' => $sink]);

        $this->assertSame(302, $response->status());
        $this->assertSame('rrrr', \file_get_contents($sink));
        $this->assertSame([], $this->hits('target'));
    }

    public function testCustomOptionsAndTheCallbackCannotTurnRedirectsBackOn(): void
    {
        $response = $this->client()
            ->withoutRedirects()
            ->withCurlOption(CURLOPT_FOLLOWLOCATION, true)
            ->beforeSending(static function (CurlHandle $ch): void {
                \curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            })
            ->get($this->redirectUrl(307));

        $this->assertSame(307, $response->status());
        $this->assertSame([], $this->hits('target'));
    }

    public function testWithRedirectsTurnsFollowingBackOn(): void
    {
        $client = $this->client()->withoutRedirects()->withRedirects();

        $this->assertTrue($client->getFollowRedirects());
        $this->assertSame('landed', $client->get($this->redirectUrl(302))->body());
    }

    // ── Response size limit ────────────────────────────────────────

    public function testABodyAtTheLimitPasses(): void
    {
        $response = $this->client()->maxResponseBytes(100_000)->get($this->url('origin', '/sized?size=100000'));

        $this->assertSame(200, $response->status());
        $this->assertSame(\str_repeat('x', 100_000), $response->body());
        $this->assertSame('100000', $response->header('Content-Length'));
    }

    public function testOneByteOverTheLimitIsATypedError(): void
    {
        $client = $this->client()->maxResponseBytes(100_000);

        try {
            $client->get($this->url('origin', '/sized?size=100001'));
            $this->fail('The oversize body was accepted.');
        } catch (HttpResponseTooLargeException $e) {
            $this->assertInstanceOf(HttpTransportException::class, $e);
            $this->assertSame(100_000, $e->getLimit());
            $this->assertSame(CURLE_WRITE_ERROR, $e->getCurlErrno());
            $this->assertStringContainsString('exceeds the limit of 100000 bytes', $e->getMessage());
        }

        // The refusal is per request: the same client serves the next one.
        $this->assertSame('landed', $client->get($this->url('origin', '/landed'))->body());
    }

    public function testTheOversizeMessageCarriesNoCredentialFromTheUrl(): void
    {
        $url = \str_replace('http://', 'http://user:pa55@', $this->url('origin', '/sized/hook-t0k3n?size=11'));

        try {
            $this->client()->withQuery(['api_key' => 's3cret'])->maxResponseBytes(1)->get($url);
            $this->fail('The oversize body was accepted.');
        } catch (HttpResponseTooLargeException $e) {
            $this->assertSame('Response body for GET 127.0.0.1 exceeds the limit of 1 bytes', $e->getMessage());
        }
    }

    public function testTheTransferIsAbortedNotJustRejectedAfterwards(): void
    {
        $started = \microtime(true);

        try {
            $this->client()->timeout(30)->maxResponseBytes(65_536)->get($this->url('origin', '/endless'));
            $this->fail('The endless body was accepted.');
        } catch (HttpResponseTooLargeException) {
            // The server writes for 10 s unless the client hangs up.
            $this->assertLessThan(5.0, \microtime(true) - $started);
        }
    }

    public function testTheLimitCountsDecodedBytes(): void
    {
        // About 1 KB on the wire, 1 MB once decoded.
        $this->expectException(HttpResponseTooLargeException::class);

        $this->client()
            ->withCurlOption(CURLOPT_ENCODING, '')
            ->maxResponseBytes(65_536)
            ->get($this->url('origin', '/gzip?size=1048576'));
    }

    public function testTheLimitAppliesToAnErrorStatusAndAnUnfollowedRedirect(): void
    {
        $this->expectException(HttpResponseTooLargeException::class);

        $this->client()->withoutRedirects()->maxResponseBytes(10)->get($this->redirectUrl(302, 11));
    }

    public function testASinkReceivesAtMostTheLimit(): void
    {
        $fits = $this->tempFile();
        $response = $this->client()->maxResponseBytes(50_000)->send('GET', $this->url('origin', '/sized?size=50000'), ['sink' => $fits]);
        $this->assertSame('', $response->body());
        $this->assertSame(50_000, \strlen((string) \file_get_contents($fits)));

        $over = $this->tempFile();

        try {
            $this->client()->maxResponseBytes(50_000)->send('GET', $this->url('origin', '/sized?size=500000'), ['sink' => $over]);
            $this->fail('The oversize download was accepted.');
        } catch (HttpResponseTooLargeException) {
            \clearstatcache();
            $this->assertLessThanOrEqual(50_000, \filesize($over));
        }
    }

    public function testACallerResourceSinkStaysOpen(): void
    {
        $handle = \fopen('php://temp', 'w+b');

        try {
            $this->client()->maxResponseBytes(10)->send('GET', $this->url('origin', '/sized?size=11'), ['sink' => $handle]);
            $this->fail('The oversize body was accepted.');
        } catch (HttpResponseTooLargeException) {
            $this->assertIsResource($handle);
            $this->assertSame(0, \fstat($handle)['size']);
            \fclose($handle);
        }
    }

    public function testASinkThatCannotBeOpenedIsStillATransportError(): void
    {
        $path = $this->tempFile() . '/not-a-directory';

        try {
            $this->client()->send('GET', $this->url('origin', '/landed'), ['sink' => $path]);
            $this->fail('An unopenable sink was accepted.');
        } catch (HttpTransportException $e) {
            $this->assertSame('Cannot open download sink for GET 127.0.0.1', $e->getMessage());
            $this->assertSame([], $this->hits('origin'));
        }
    }

    public function testCustomOptionsAndTheCallbackCannotTakeTheWritePath(): void
    {
        $this->expectException(HttpResponseTooLargeException::class);

        $this->client()
            ->withCurlOption(CURLOPT_WRITEFUNCTION, static fn ($ch, string $chunk): int => \strlen($chunk))
            ->beforeSending(static function (CurlHandle $ch): void {
                \curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            })
            ->maxResponseBytes(10)
            ->get($this->url('origin', '/sized?size=11'));
    }

    public function testNoLimitByDefaultAndAfterNull(): void
    {
        $url = $this->url('origin', '/sized?size=2000000');

        $this->assertSame(2_000_000, \strlen($this->client()->get($url)->body()));
        $this->assertSame(2_000_000, \strlen($this->client()->maxResponseBytes(1)->maxResponseBytes(null)->get($url)->body()));
    }

    #[DataProvider('uselessLimits')]
    public function testALimitBelowOneByteIsRefused(int $bytes): void
    {
        $this->expectException(InvalidArgumentException::class);

        HttpClient::create()->maxResponseBytes($bytes);
    }

    // ── Helpers ────────────────────────────────────────────────────

    private function client(): HttpClient
    {
        return HttpClient::create()->allowInsecureTransport()->timeout(10);
    }

    private function url(string $server, string $path): string
    {
        return self::$servers[$server]['base'] . $path;
    }

    private function redirectUrl(int $status, int $size = 0): string
    {
        return $this->url('origin', '/redirect?status=' . $status . '&size=' . $size . '&to=' . \rawurlencode($this->url('target', '/landed')));
    }

    /** @return list<array{method: string, path: string, authorization: ?string, body: string}> */
    private function hits(string $server): array
    {
        $log = self::$servers[$server]['root'] . '/hits.log';
        \clearstatcache();
        $lines = \is_file($log) ? \file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return \array_map(static fn (string $line): array => \json_decode($line, true), $lines ?: []);
    }

    private function tempFile(): string
    {
        return $this->files[] = (string) \tempnam(\sys_get_temp_dir(), 'rzhttp');
    }
}
