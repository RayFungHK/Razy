<?php

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Error\ErrorReporter;
use Razy\Exception\OAuthException;
use Razy\Exception\PackageIntegrityException;
use Razy\Http\BoundedBodyWriter;
use Razy\Http\ClientInterface;
use Razy\Http\HttpClient;
use Razy\Http\HttpTransportException;
use Razy\Http\LogTarget;
use Razy\Logger;
use Razy\OAuth2 as LegacyOAuth2;
use Razy\Office365SSO;
use Razy\PackageManager;
use Razy\PackageVerifier;
use Razy\RepoInstaller;
use Razy\RepositoryManager;
use Razy\RepositoryTrustBanner;
use Razy\Security\OAuth\OAuth2;
use Razy\Security\OAuth\OAuthConfig;
use Razy\Security\OAuth\ProviderInterface;
use Razy\Security\OAuth\StateSigner;
use Razy\Security\OAuth\TokenResponse;
use Razy\SSE;
use Razy\SSE\StreamProxy;
use Razy\Terminal;
use Razy\WebSocket\Client as WebSocketClient;
use ReflectionClass;
use ReflectionMethod;
use ReflectionObject;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * An error names a URL by its host only. Canaries sit in the userinfo, the
 * path, the query and the fragment, and must not appear in a message, in the
 * previous chain, in a property, in the framework's stack frames or in a log.
 *
 * The canary URL is never an argument of a method of this test: PHP would put
 * it in the test's own stack frames.
 */
#[CoversClass(LogTarget::class)]
#[CoversClass(RepositoryTrustBanner::class)]
#[CoversClass(HttpClient::class)]
#[CoversClass(StreamProxy::class)]
final class HttpErrorRedactionTest extends TestCase
{
    private const CANARIES = ['CANARYUSER', 'CANARYPASS', 'CANARYPATH', 'CANARYQUERY', 'CANARYFRAGMENT'];

    private const TAIL = 'CANARYUSER:CANARYPASS@127.0.0.1:%d/CANARYPATH?token=CANARYQUERY#CANARYFRAGMENT';

    /** @var array<string, string|false> */
    private array $ini = [];

    protected function setUp(): void
    {
        // Stack frames with whole arguments: the least forgiving PHP setting.
        foreach (['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000000'] as $key => $value) {
            $this->ini[$key] = \ini_set($key, $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->ini as $key => $value) {
            if ($value !== false) {
                \ini_set($key, $value);
            }
        }
        ErrorReporter::setLogger(null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function hosts(): iterable
    {
        yield 'everything' => ['https://u:p@api.example.com:8443/a?b=c#d', 'api.example.com'];
        yield 'ipv6' => ['https://u:p@[2001:db8::1]:443/a', '[2001:db8::1]'];
        yield 'protocol relative' => ['//u:p@example.com/a', 'example.com'];
        yield 'idn' => ['https://bücher.example/a', 'bücher.example'];
        yield 'two at signs' => ['https://u:p@ss@example.com/a', 'example.com'];
        yield 'relative' => ['/a?token=c', 'the request'];
        yield 'no scheme' => ['u:p@example.com/a', 'the request'];
        yield 'unparsable' => ['https://u:p@example.com:99999999/a', 'the request'];
        yield 'encoded at sign' => ['https://u%3Ap%40example.com/a', 'the request'];
        yield 'backslash' => ['https://secret\example.com/a', 'the request'];
        yield 'slash in the user' => ['https://CANARY/x@example.com/a', 'the request'];
        yield 'question mark in the user' => ['https://CANARY?x@example.com/a', 'the request'];
        yield 'hash in the password' => ['https://u:p@CANARY#x@example.com/a', 'the request'];
        yield 'digits, then a slash, in the password' => ['https://CANARY:123/x@example.com/a', 'the request'];
        yield 'no scheme, port-like password' => ['CANARY:123/x@example.com/a', 'the request'];
        yield 'encoded at sign in the query' => ['https://example.com/a?mail=b%40c', 'example.com'];
        yield 'empty' => ['', 'the request'];
    }

    #[DataProvider('hosts')]
    public function testLogTargetNamesTheHostOnly(string $url, string $expected): void
    {
        $this->assertSame($expected, LogTarget::host($url));
    }

    public function testTransportFailure(): void
    {
        $url = 'http://' . \sprintf(self::TAIL, $this->closedPort());

        try {
            HttpClient::create()->allowInsecureTransport()->send('post', $url);
            $this->fail('Nothing listens there.');
        } catch (HttpTransportException $e) {
            $this->assertSame(HttpTransportException::class, $e::class);
            $this->assertSame(CURLE_COULDNT_CONNECT, $e->getCode());
            $this->assertSame(CURLE_COULDNT_CONNECT, $e->getCurlErrno());
            $this->assertSame('HTTP transport failure for POST 127.0.0.1: ' . \curl_strerror(CURLE_COULDNT_CONNECT), $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testTransportFailureThroughEveryVerbAndTheQueryOption(): void
    {
        $client = HttpClient::create()->allowInsecureTransport()->withQuery(['key' => 'CANARYQUERY']);
        $url = 'http://' . \sprintf(self::TAIL, $this->closedPort());

        foreach (['get', 'post', 'put', 'patch', 'delete', 'head', 'options'] as $verb) {
            try {
                $client->{$verb}($url);
                $this->fail('Nothing listens there.');
            } catch (HttpTransportException $e) {
                $this->assertStringContainsString('127.0.0.1', $e->getMessage());
                $this->assertNoCanary($e);
            }
        }
    }

    public function testInsecureTransportRejection(): void
    {
        $url = 'http://' . \sprintf(self::TAIL, 80);

        try {
            HttpClient::create()->get($url);
            $this->fail('Plain HTTP was accepted.');
        } catch (HttpTransportException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertStringStartsWith('Insecure transport rejected (HTTPS required) for 127.0.0.1 ', $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testSinkOpenFailure(): void
    {
        $url = 'https://' . \sprintf(self::TAIL, 443);

        try {
            HttpClient::create()->send('GET', $url, ['sink' => __FILE__ . '/CANARYPATH?token=CANARYQUERY']);
            $this->fail('The sink was opened.');
        } catch (HttpTransportException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertSame('Cannot open download sink for GET 127.0.0.1', $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testResponseTooLarge(): void
    {
        $url = 'https://' . \sprintf(self::TAIL, 443);
        $e = (new BoundedBodyWriter(10))->tooLarge('get', $url, CURLE_WRITE_ERROR);

        $this->assertSame('Response body for GET 127.0.0.1 exceeds the limit of 10 bytes', $e->getMessage());
        $this->assertNoCanary($e);
    }

    public function testStreamProxyWarning(): void
    {
        $log = new Logger(null, 'debug', 'Y-m-d', true);
        ErrorReporter::setLogger($log);
        $url = 'https://' . \sprintf(self::TAIL, $this->closedPort());

        $result = (new StreamProxy(new SSE(writer: static function (string $frame): void {
        })))->relay($url);

        $this->assertSame(StreamProxy::RESULT_FAILED, $result);
        $logged = \print_r($log->getBuffer(), true);
        $this->assertStringContainsString('upstream 127.0.0.1 failed: cURL error ' . CURLE_COULDNT_CONNECT . ': ' . \curl_strerror(CURLE_COULDNT_CONNECT), $logged);
        $this->assertTextHasNoCanary($logged);
    }

    public function testLegacyOAuthWrappers(): void
    {
        $url = 'https://' . \sprintf(self::TAIL, $this->closedPort());
        $caught = [];

        try {
            (new LegacyOAuth2('id', 'secret', 'https://app.example/cb'))->httpGet($url, 'token');
        } catch (OAuthException $e) {
            $caught[] = $e;
        }
        try {
            (new LegacyOAuth2('id', 'secret', 'https://app.example/cb'))->setTokenUrl($url)->getAccessToken('code');
        } catch (OAuthException $e) {
            $caught[] = $e;
        }
        try {
            (new Office365SSO('id', 'secret', 'https://app.example/cb'))->httpPost($url, [], 'token');
        } catch (OAuthException $e) {
            $caught[] = $e;
        }

        $this->assertCount(3, $caught);
        foreach ($caught as $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(HttpTransportException::class, $e->getPrevious());
            $this->assertStringContainsString('127.0.0.1', $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testTokenEndpointWrapper(): void
    {
        $provider = new class() implements ProviderInterface {
            public int $port = 0;

            // base64: the provider is a frame argument, so print_r() of it must show no canary.
            public string $format = '';

            public function name(): string
            {
                return 'stub';
            }

            public function authorizeUrl(): string
            {
                return 'https://provider.example/authorize';
            }

            public function tokenUrl(): string
            {
                return 'https://' . \sprintf((string) \base64_decode($this->format), $this->port);
            }

            public function authorizeParams(array $defaults): array
            {
                return $defaults;
            }

            public function fetchUser(ClientInterface $client, TokenResponse $token): array
            {
                return [];
            }
        };
        $provider->port = $this->closedPort();
        $provider->format = \base64_encode(self::TAIL);
        $signer = (new ReflectionClass(StateSigner::class))->newInstanceWithoutConstructor();

        try {
            (new OAuth2(HttpClient::create(), $signer))->refresh($provider, new OAuthConfig('id', 'secret', 'https://app.example/cb'), 'refresh');
            $this->fail('Nothing listens there.');
        } catch (OAuthException $e) {
            $this->assertStringStartsWith('Token endpoint unreachable: HTTP transport failure for POST 127.0.0.1: ', $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testNonHttpsEndpointWarning(): void
    {
        $warnings = [];
        \set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);

        try {
            (new LegacyOAuth2('id', 'secret', 'https://app.example/cb'))
                ->setAuthorizeUrl('http://' . \sprintf(self::TAIL, 80))
                ->setTokenUrl('http://' . \sprintf(self::TAIL, 80));
        } finally {
            \restore_error_handler();
        }

        $this->assertSame([
            'OAuth2 authorize URL should use HTTPS (host: 127.0.0.1)',
            'OAuth2 token URL should use HTTPS (host: 127.0.0.1)',
        ], $warnings);
    }

    public function testArtifactUrlRejection(): void
    {
        try {
            PackageVerifier::assertSecureUrl('http://' . \sprintf(self::TAIL, 80), false);
            $this->fail('Plain HTTP was accepted.');
        } catch (PackageIntegrityException $e) {
            $this->assertStringStartsWith('Insecure artifact URL rejected (HTTPS required) for 127.0.0.1 ', $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testInvalidWebSocketUrl(): void
    {
        try {
            WebSocketClient::connect('ws:CANARYUSER:CANARYPASS@/CANARYPATH?token=CANARYQUERY');
            $this->fail('A URL without a host was accepted.');
        } catch (RuntimeException $e) {
            $this->assertSame('Invalid WebSocket URL for the request', $e->getMessage());
            $this->assertNoCanary($e);
        }
    }

    public function testWebSocketConnectFailureDoesNotNameAnUnsafeHost(): void
    {
        foreach (['ws://CANARYUSER%3ACANARYPASS%40127.0.0.1/', 'ws://CANARYUSER/x@127.0.0.1/'] as $url) {
            try {
                WebSocketClient::connect($url, [], 1);
                $this->fail('Connected to a malformed host.');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('Failed to connect for the request: ', $e->getMessage());
                $this->assertNoCanary($e);
            }
        }
    }

    public function testErrorsOutsideTheTransportKeepTheUrlOutOfTheirFrames(): void
    {
        $url = 'https://' . \sprintf(self::TAIL, 443);
        $proxy = new StreamProxy(new SSE(writer: static function (string $frame): void {
        }));
        $calls = [
            'query of the wrong type' => static fn () => HttpClient::create()->send('GET', $url, ['query' => 'a=b']),
            'NUL byte' => static fn () => HttpClient::create()->get($url . "\0"),
            'NUL byte, stream proxy' => static fn () => $proxy->relay($url . "\0"),
            'NUL byte, repository' => static fn () => (new RepositoryManager([]))->fetchIndex($url . "\0"),
            'repository format' => static fn () => new RepoInstaller('CANARYUSER:CANARYPASS@host/a/b?t=CANARYQUERY', '/unused'),
            'a notifier that throws' => static fn () => (new RepositoryManager([], static function (string $type): void {
                throw new RuntimeException($type);
            }))->fetchIndex($url),
        ];

        foreach ($calls as $name => $call) {
            $caught = null;
            try {
                $call();
            } catch (Throwable $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, $name);
            $this->assertNoCanary($caught);
            foreach ($caught->getTrace() as $frame) {
                if (\str_starts_with($frame['function'], 'curl_')) {
                    $this->assertTextHasNoCanary(\print_r($frame['args'] ?? [], true));
                }
            }
        }
    }

    public function testRepositoryErrorNotifications(): void
    {
        $errors = [];
        $notify = static function (string $type, mixed ...$data) use (&$errors): void {
            if ($type === RepositoryManager::TYPE_ERROR) {
                $errors[] = $data;
            }
        };
        $port = $this->closedPort();

        foreach (['http', 'https'] as $scheme) {
            // No query here: buildRawUrl() appends the file name to the repository URL.
            $repo = $scheme . '://CANARYUSER:CANARYPASS@127.0.0.1:' . $port . '/CANARYPATH';
            (new RepositoryManager([$repo => 'main'], $notify))->fetchIndex($repo);
        }

        // Rejected as insecure (2 notices), then unreachable (2 notices).
        $this->assertCount(4, $errors);
        $this->assertTextHasNoCanary(\print_r($errors, true));
        $this->assertStringContainsString('127.0.0.1', \print_r($errors, true));
    }

    public function testInstallerErrorNotifications(): void
    {
        $errors = [];
        $installer = new RepoInstaller('owner/repo', \sys_get_temp_dir() . '/unused', static function (string $type, mixed ...$data) use (&$errors): void {
            if ($type === RepoInstaller::TYPE_ERROR) {
                $errors[] = $data;
            }
        });
        $download = new ReflectionMethod($installer, 'downloadArchive');

        // With the opt-in set, an unknown scheme is still rejected; https reaches the transport.
        $before = PackageManager::$allowInsecureTransport;
        PackageManager::$allowInsecureTransport = true;
        try {
            $download->invoke($installer, 'gopher://' . \sprintf(self::TAIL, 70));
            $download->invoke($installer, 'https://' . \sprintf(self::TAIL, $this->closedPort()));
        } finally {
            PackageManager::$allowInsecureTransport = $before;
        }

        $this->assertCount(2, $errors);
        $this->assertTextHasNoCanary(\print_r($errors, true));
        $this->assertStringContainsString('127.0.0.1', \print_r($errors, true));
    }

    public function testCliLookupAndTrustLines(): void
    {
        $manager = new RepositoryManager([]);
        (new ReflectionProperty($manager, 'indexTrust'))->setValue($manager, [
            'https://CANARYUSER:CANARYPASS@one.example/CANARYPATH?token=CANARYQUERY' => RepositoryManager::TRUST_INVALID,
            'https://two.example/CANARYPATH' => RepositoryManager::TRUST_UNSIGNED,
            'https://three.example/CANARYPATH' => RepositoryManager::TRUST_SIGNED,
            '/srv/CANARYPATH' => RepositoryManager::TRUST_UNSIGNED,
        ]);
        $terminal = (new Terminal('test'))->logging(true);

        \ob_start();
        try {
            $info = RepositoryTrustBanner::moduleInfo($terminal, $manager, 'vendor/missing', 'not found', 'modules');
        } finally {
            $printed = (string) \ob_get_clean();
        }

        $this->assertNull($info);
        $this->assertTextHasNoCanary($printed . \print_r($terminal, true));
        foreach ([
            '[SIGNATURE INVALID]', 'one.example — index.sig failed verification', '[UNVERIFIED]', 'two.example — no index.sig',
            '[SIGNED]', 'three.example — index verified', 'a repository — no index.sig', 'not found',
            'Use search command to find available modules:', 'php Razy.phar search vendor/missing',
        ] as $expected) {
            $this->assertStringContainsString($expected, $printed);
        }
    }

    private function closedPort(): int
    {
        $probe = \stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
        \fclose($probe);

        return $port;
    }

    private function assertTextHasNoCanary(string $text): void
    {
        foreach (self::CANARIES as $canary) {
            $this->assertStringNotContainsString($canary, $text);
        }
    }

    private function assertNoCanary(Throwable $exception): void
    {
        $framesSeen = 0;

        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $this->assertTextHasNoCanary($e->getMessage());

            foreach ((new ReflectionObject($e))->getProperties() as $property) {
                if ($property->isInitialized($e)) {
                    $this->assertTextHasNoCanary(\print_r($property->getValue($e), true));
                }
            }

            foreach ($e->getTrace() as $frame) {
                $class = $frame['class'] ?? '';
                if (!\str_starts_with($class, 'Razy\\') || \str_starts_with($class, 'Razy\Tests\\')) {
                    continue;
                }
                ++$framesSeen;
                $this->assertArrayHasKey('args', $frame, 'zend.exception_ignore_args did not take effect');
                $this->assertTextHasNoCanary(\print_r($frame['args'], true));
            }
        }

        $this->assertGreaterThan(0, $framesSeen);
    }
}
