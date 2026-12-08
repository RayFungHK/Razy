<?php

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use CurlHandle;
use OpenSSLCertificateSigningRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Env;
use Razy\Error\ErrorReporter;
use Razy\Http\HttpClient;
use Razy\Http\HttpTransportException;
use Razy\Http\RedirectPolicy;
use Razy\Logger;
use Razy\Package\PackageRunner;
use Razy\PackageManager;
use Razy\PackageManager\HttpTransport;
use Razy\RepoInstaller;
use Razy\SSE;
use Razy\SSE\StreamProxy;

/**
 * Without the insecure-transport opt-in no request starts on plain HTTP, and one
 * that starts on HTTPS is not redirected to it, against two real local servers: an HTTPS origin with
 * a self-signed certificate and a plain-HTTP target.
 */
#[CoversClass(RedirectPolicy::class)]
#[CoversClass(HttpClient::class)]
#[CoversClass(HttpTransport::class)]
#[CoversClass(RepoInstaller::class)]
#[CoversClass(StreamProxy::class)]
#[CoversClass(PackageRunner::class)]
final class HttpsRedirectTest extends TestCase
{
    private const OPT_IN = 'RAZY_ALLOW_INSECURE_TRANSPORT';

    private const SECRET_PATH = '/hook-t0k3n?sig=s3cret';

    private static string $dir = '';

    /** @var list<resource> */
    private static array $processes = [];

    /** @var array<string, string> */
    private static array $bases = [];

    /** @var array{array<string, mixed>, array<string, mixed>, string|false} */
    private array $saved;

    private bool $flag = false;

    public static function setUpBeforeClass(): void
    {
        self::$dir = \sys_get_temp_dir() . '/rztls-' . \bin2hex(\random_bytes(6));
        \mkdir(self::$dir);

        if (!self::writeCertificate()) {
            return;
        }

        foreach (['https' => self::$dir . '/server.pem', 'http' => null] as $scheme => $pem) {
            $base = self::startServer($scheme, $pem);
            if ($base !== null) {
                self::$bases[$scheme] = $base;
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$processes as $process) {
            \proc_terminate($process);
            \proc_close($process);
        }
        self::$processes = [];
        self::$bases = [];

        foreach (\glob(self::$dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        if (\count(self::$bases) !== 2) {
            $this->markTestSkipped('Could not start the local HTTPS and HTTP servers.');
        }

        $this->saved = [
            \array_intersect_key($_ENV, [self::OPT_IN => true]),
            \array_intersect_key($_SERVER, [self::OPT_IN => true]),
            \getenv(self::OPT_IN),
        ];
        $this->optIn(null);
        $this->flag = PackageManager::$allowInsecureTransport;
        PackageManager::$allowInsecureTransport = false;

        foreach (['https', 'http'] as $scheme) {
            @\unlink(self::$dir . '/' . $scheme . '.log');
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->saved)) {
            return;
        }

        [$env, $server, $process] = $this->saved;
        $this->optIn(null);
        $_ENV += $env;
        $_SERVER += $server;
        if ($process !== false) {
            \putenv(self::OPT_IN . '=' . $process);
        }
        PackageManager::$allowInsecureTransport = $this->flag;
    }

    /** @return iterable<string, array{int}> */
    public static function redirectStatuses(): iterable
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            yield (string) $status => [$status];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function methods(): iterable
    {
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            yield $method => [$method];
        }
    }

    /** @return iterable<string, array{string, string}> The URL around `host:port`, and the host the log names */
    public static function plainUpstreams(): iterable
    {
        yield 'http' => ['http://%s/hook-t0k3n?sig=s3cret', '127.0.0.1'];
        yield 'upper case' => ['HTTP://%s/hook-t0k3n', '127.0.0.1'];
        yield 'no scheme' => ['%s/hook-t0k3n?sig=s3cret', '(unknown host)'];
        yield 'no scheme, userinfo' => ['user:s3cret@%s/', '(unknown host)'];
        yield 'three slashes' => ['http:///%s/hook-t0k3n', '(unknown host)'];
    }

    // ── Helpers ────────────────────────────────────────────────────

    private static function writeCertificate(): bool
    {
        // An own config file: Windows builds have no default openssl.cnf path.
        $config = self::$dir . '/openssl.cnf';
        \file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=CA:TRUE\n");
        $options = ['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];

        $key = \openssl_pkey_new($options);
        $csr = $key === false ? false : \openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
        $certificate = $csr instanceof OpenSSLCertificateSigningRequest ? \openssl_csr_sign($csr, null, $key, 1, $options) : false;
        if ($certificate === false
            || !\openssl_x509_export($certificate, $certificatePem)
            || !\openssl_pkey_export($key, $keyPem, null, $options)) {
            return false;
        }

        \file_put_contents(self::$dir . '/cert.pem', $certificatePem);
        \file_put_contents(self::$dir . '/server.pem', $certificatePem . $keyPem);

        return true;
    }

    private static function startServer(string $scheme, ?string $pem): ?string
    {
        $probe = @\stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            return null;
        }
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
        \fclose($probe);

        $cmd = [\PHP_BINARY, __DIR__ . '/fixtures/https-redirect/server.php', (string) $port, self::$dir . '/' . $scheme . '.log'];
        if ($pem !== null) {
            $cmd[] = $pem;
        }
        $output = ['file', self::$dir . '/server-' . $scheme . '.out', 'a'];
        $process = @\proc_open($cmd, [1 => $output, 2 => $output], $pipes);
        if (!\is_resource($process)) {
            return null;
        }
        self::$processes[] = $process;

        for ($i = 0; $i < 50; ++$i) {
            $socket = @\fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($socket !== false) {
                \fclose($socket);

                return $scheme . '://127.0.0.1:' . $port;
            }
            \usleep(100000);
        }

        return null;
    }

    // ── HttpClient ─────────────────────────────────────────────────

    #[DataProvider('redirectStatuses')]
    public function testARedirectToPlainHttpIsRefused(int $status): void
    {
        $e = $this->refusal($this->client(), 'GET', $this->redirect($this->cleartext(), $status));

        $this->assertSame(
            'Insecure redirect refused (HTTPS required) for GET 127.0.0.1'
            . ' — allowInsecureTransport(true) / RAZY_ALLOW_INSECURE_TRANSPORT=1 only for a trusted local mirror.',
            $e->getMessage(),
        );
        $this->assertSame(CURLE_UNSUPPORTED_PROTOCOL, $e->getCurlErrno());
        $this->assertSame([], $this->hits('http'));
        $this->assertCount(1, $this->hits('https'));
    }

    #[DataProvider('methods')]
    public function testEveryMethodIsRefused(string $method): void
    {
        $e = $this->refusal($this->client()->retry(2, 1), $method, $this->redirect($this->cleartext(), 307));

        $this->assertStringContainsString('for ' . $method . ' 127.0.0.1', $e->getMessage());
        $this->assertSame([], $this->hits('http'));
        $this->assertCount(1, $this->hits('https'), 'A refusal is not retried.');
    }

    public function testALaterHopIsRefusedToo(): void
    {
        $this->refusal($this->client(), 'GET', $this->redirect($this->redirect($this->cleartext())));

        $this->assertCount(2, $this->hits('https'));
        $this->assertSame([], $this->hits('http'));
    }

    public function testASinkReceivesNeitherTheRedirectBodyNorTheTarget(): void
    {
        $sink = self::$dir . '/sink';

        try {
            $this->client()->maxResponseBytes(1000)->send('GET', $this->redirect($this->cleartext()), ['sink' => $sink]);
            $this->fail('The redirect to plain HTTP was followed.');
        } catch (HttpTransportException) {
            $this->assertSame('', (string) \file_get_contents($sink));
        }
        $this->assertSame([], $this->hits('http'));
    }

    public function testRedirectsThatStayOnHttpsAreFollowed(): void
    {
        foreach ([self::$bases['https'] . '/landed', '/landed', \substr(self::$bases['https'], \strlen('https:')) . '/landed'] as $to) {
            $this->assertSame('landed', $this->client()->get($this->redirect($to))->body(), $to);
        }
    }

    public function testCustomOptionsAndTheCallbackCannotWidenRedirects(): void
    {
        $client = $this->client()
            ->withCurlOption(CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS)
            ->beforeSending(static function (CurlHandle $ch): void {
                \curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            });
        if (\defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $client->withCurlOption(\constant('CURLOPT_REDIR_PROTOCOLS_STR'), 'http,https');
        }

        $this->refusal($client, 'GET', $this->redirect($this->cleartext()));
        $this->assertSame([], $this->hits('http'));
    }

    // ── The start URL ──────────────────────────────────────────────

    public function testASchemelessBaseUrlIsNotSentInCleartext(): void
    {
        $authority = $this->plainAuthority();

        foreach ([$authority, 'user@' . $authority] as $base) {
            $e = $this->refusal($this->client()->baseUrl($base), 'GET', '/landed');

            $this->assertSame('HTTP transport failure for GET the request: Unsupported protocol', $e->getMessage(), $base);
            $this->assertSame(CURLE_UNSUPPORTED_PROTOCOL, $e->getCurlErrno(), $base);
        }
        $this->assertSame([], $this->hits('http'));
    }

    public function testAnHttpUrlThatDoesNotParseIsRefusedBeforeTheTransfer(): void
    {
        $tail = '/' . $this->plainAuthority() . '/landed';

        foreach (['http://' . $tail, 'HTTP://' . $tail] as $url) {
            $e = $this->refusal($this->client(), 'GET', $url);

            $this->assertStringStartsWith('Insecure transport rejected (HTTPS required) for ', $e->getMessage(), $url);
            $this->assertSame(0, $e->getCurlErrno(), $url);
        }
        $this->refusal($this->client()->baseUrl('http:///' . $this->plainAuthority()), 'GET', '/landed');
        $this->assertFalse((new HttpTransport())->download('http://' . $tail, self::$dir . '/sink'));
        $this->assertSame([], $this->hits('http'));
    }

    public function testNeitherTheCallbackNorACustomOptionMovesTheStartToPlainHttp(): void
    {
        $authority = $this->plainAuthority();

        foreach (['http://' . $authority . '/landed', $authority . '/landed'] as $to) {
            $client = $this->client()
                ->withCurlOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS)
                ->beforeSending(static function (CurlHandle $ch) use ($to): void {
                    \curl_setopt($ch, CURLOPT_URL, $to);
                    \curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
                    if (\defined('CURLOPT_PROTOCOLS_STR')) {
                        \curl_setopt($ch, \constant('CURLOPT_PROTOCOLS_STR'), 'http,https');
                    }
                });

            $e = $this->refusal($client, 'GET', self::$bases['https'] . '/landed');

            $this->assertSame('HTTP transport failure for GET 127.0.0.1: Unsupported protocol', $e->getMessage(), $to);
        }
        $this->assertSame([], $this->hits('http'));
    }

    public function testTheOptInStillAllowsEveryPlainStartUrl(): void
    {
        $authority = $this->plainAuthority();
        $unparsed = 'http:///' . $authority . '/landed';

        $this->assertSame('landed', $this->client()->allowInsecureTransport()->baseUrl($authority)->get('/landed')->body());
        $this->assertSame('landed', $this->client()->allowInsecureTransport()->get($unparsed)->body());

        $this->optIn('1');
        $this->assertSame('landed', $this->client()->baseUrl($authority)->get('/landed')->body());
        $this->assertSame('landed', $this->client()->get($unparsed)->body());
        $this->assertCount(4, $this->hits('http'));
    }

    public function testWithoutRedirectsStillReturnsThe3xx(): void
    {
        $response = $this->client()->withoutRedirects()->get($this->redirect($this->cleartext()));

        $this->assertSame(302, $response->status());
        $this->assertSame('redirect-body', $response->body());
        $this->assertSame($this->cleartext(), $response->header('Location'));
        $this->assertSame([], $this->hits('http'));
    }

    public function testTheClientFlagAllowsTheRedirect(): void
    {
        $client = $this->client()->allowInsecureTransport();

        $this->assertSame('landed', $client->get($this->redirect($this->cleartext()))->body());
        $this->assertCount(1, $this->hits('http'));
    }

    public function testTheEnvironmentOptInAllowsTheRedirectOnlyAsOneOrTrue(): void
    {
        $this->optIn('0');
        $this->refusal($this->client(), 'GET', $this->redirect($this->cleartext()));
        $this->assertSame([], $this->hits('http'));

        $this->optIn('1');
        $this->assertSame('landed', $this->client()->get($this->redirect($this->cleartext()))->body());
        $this->assertCount(1, $this->hits('http'));
    }

    public function testThePackageManagerFlagDoesNotAllowItAsItDoesNotAllowAPlainStartUrl(): void
    {
        PackageManager::$allowInsecureTransport = true;

        $this->refusal($this->client(), 'GET', $this->redirect($this->cleartext()));
        $this->refusal($this->client(), 'GET', $this->cleartext());
        $this->assertSame([], $this->hits('http'));
    }

    // ── The other outbound paths ───────────────────────────────────

    public function testAnArchiveInstallIsRefused(): void
    {
        $run = $this->drive('repo-installer', $this->redirect($this->cleartext()));

        $this->assertFalse($run['result']);
        $this->assertCount(1, $run['errors']);
        $this->assertStringStartsWith('Download failed | Insecure redirect refused (HTTPS required) for GET 127.0.0.1', $run['errors'][0]);
        $this->assertStringNotContainsString('s3cret', $run['errors'][0]);
        $this->assertSame([], $this->hits('http'));
    }

    public function testAPackageDownloadIsRefused(): void
    {
        $run = $this->drive('transport', $this->redirect($this->cleartext()));

        $this->assertSame(['result' => false, 'saved' => ''], $run);
        $this->assertSame([], $this->hits('http'));
    }

    public function testTheStreamProxyRefusesAndRelaysNothing(): void
    {
        $run = $this->drive('stream-proxy', $this->redirect($this->cleartext()));

        $this->assertSame(StreamProxy::RESULT_FAILED, $run['result']);
        $this->assertStringContainsString('upstream 127.0.0.1 failed: insecure redirect refused (HTTPS required)', $run['log']);
        $this->assertStringNotContainsString('s3cret', $run['log']);
        $this->assertStringNotContainsString('redirect-body', $run['out']);
        $this->assertStringContainsString('data: ' . StreamProxy::ERROR_MESSAGE, $run['out']);
        $this->assertSame([], $this->hits('http'));
    }

    public function testTheStreamProxyFollowsARedirectToPlainHttpWithEitherOptIn(): void
    {
        foreach ([['stream-proxy', '1'], ['stream-proxy-instance-opt-in', '']] as [$path, $optIn]) {
            $run = $this->drive($path, $this->redirect($this->cleartext()), $optIn);

            $this->assertSame(StreamProxy::RESULT_COMPLETED, $run['result'], $path);
            $this->assertStringContainsString('landed', $run['out'], $path);
        }
        $this->assertCount(2, $this->hits('http'));
    }

    public function testTheStreamProxyRelaysAnHttpsUpstreamWithoutTheOptIn(): void
    {
        $run = $this->drive('stream-proxy', $this->redirect(self::$bases['https'] . '/landed'));

        $this->assertSame(StreamProxy::RESULT_COMPLETED, $run['result'], $run['log']);
        $this->assertStringContainsString('landed', $run['out']);
        $this->assertCount(2, $this->hits('https'));
    }

    #[DataProvider('plainUpstreams')]
    public function testTheStreamProxySendsNothingToAPlainUpstream(string $form, string $named): void
    {
        foreach (['relay', 'proxy'] as $call) {
            $listener = \stream_socket_server('tcp://127.0.0.1:0');
            $this->assertNotFalse($listener);
            $url = \sprintf($form, \stream_socket_get_name($listener, false));
            $headers = ['Authorization: Bearer s3cret'];

            // The time limit ends the call if a request does go out: nothing answers it.
            [$out, $logged] = $this->streamed(static function (SSE $sse) use ($call, $url, $headers): void {
                $call === 'proxy'
                    ? $sse->proxy($url, $headers, 'POST', 'body-s3cret', 2)
                    : (new StreamProxy($sse))->relay($url, $headers, 'POST', 'body-s3cret', 2);
            });

            $this->assertFalse(@\stream_socket_accept($listener, 0.2), $call . ': a connection was opened');
            \fclose($listener);
            $this->assertSame("retry: 3000\n\nevent: error\ndata: upstream unavailable\n\n", $out, $call);
            $this->assertStringContainsString(
                'upstream ' . $named . ' failed: insecure transport refused (HTTPS required)'
                . ' — allowInsecureTransport(true) / RAZY_ALLOW_INSECURE_TRANSPORT=1 only for a trusted local server',
                $logged,
                $call,
            );
            $this->assertStringNotContainsString('s3cret', $logged, $call);
            $this->assertStringNotContainsString('t0k3n', $logged, $call);
        }
    }

    public function testTheStreamProxyInstanceOptInAllowsAPlainUpstreamForThatInstanceOnly(): void
    {
        $results = [];
        $this->streamed(function (SSE $sse) use (&$results): void {
            $opted = (new StreamProxy($sse))->allowInsecureTransport();
            $results['opted in'] = $opted->relay($this->cleartext(), timeout: 10);
            $results['again'] = $opted->relay($this->plainAuthority() . '/landed', timeout: 10);
            $results['another instance'] = (new StreamProxy($sse))->relay($this->cleartext(), timeout: 10);
            $results['withdrawn'] = $opted->allowInsecureTransport(false)->relay($this->cleartext(), timeout: 10);
        });

        $this->assertSame([
            'opted in' => StreamProxy::RESULT_COMPLETED,
            'again' => StreamProxy::RESULT_COMPLETED,
            'another instance' => StreamProxy::RESULT_FAILED,
            'withdrawn' => StreamProxy::RESULT_FAILED,
        ], $results);
        $this->assertCount(2, $this->hits('http'));
    }

    public function testTheStreamProxyReadsTheEnvironmentOptInButNotThePackageManagerFlag(): void
    {
        PackageManager::$allowInsecureTransport = true;
        $results = [];
        $this->streamed(function (SSE $sse) use (&$results): void {
            $proxy = new StreamProxy($sse);
            // Read for every call: "1" must not stay with the instance.
            foreach (['0', '1', '0'] as $value) {
                $this->optIn($value);
                $results[] = $proxy->relay($this->cleartext(), timeout: 10);
            }
        });

        $this->assertSame([StreamProxy::RESULT_FAILED, StreamProxy::RESULT_COMPLETED, StreamProxy::RESULT_FAILED], $results);
        $this->assertCount(1, $this->hits('http'));
    }

    public function testAPlainHealthcheckFollowsNoRedirectEither(): void
    {
        $viaHttps = self::$bases['http'] . '/?to=' . \rawurlencode($this->redirect($this->cleartext()));

        $this->assertFalse($this->drive('healthcheck', $viaHttps)['result']);
        $this->assertSame([], $this->hits('https'));
        $this->assertCount(1, $this->hits('http'));
        $this->assertTrue($this->drive('healthcheck', $this->cleartext())['result']);
    }

    public function testAnHttpsHealthcheckIsNotSentToPlainHttp(): void
    {
        $this->assertFalse($this->drive('healthcheck', $this->redirect($this->cleartext()))['result']);
        $this->assertCount(1, $this->hits('https'));
        $this->assertSame([], $this->hits('http'));

        $this->assertTrue($this->drive('healthcheck', self::$bases['https'] . '/up')['result']);

        // As before with the opt-in: followed, and the first status line still decides.
        $this->assertFalse($this->drive('healthcheck', $this->redirect($this->cleartext()), '1')['result']);
        $this->assertCount(1, $this->hits('http'));
    }

    public function testTheStreamWrapperFallbackFailsInsteadOfFollowing(): void
    {
        $refused = $this->drive('stream-wrapper', $this->redirect($this->cleartext()));
        $this->assertFalse($refused['result']);
        $this->assertSame([], $this->hits('http'));

        $this->assertSame('landed', $this->drive('stream-wrapper', self::$bases['https'] . '/file')['result']);

        $this->assertSame('landed', $this->drive('stream-wrapper', $this->redirect($this->cleartext()), '1')['result']);
        $this->assertCount(1, $this->hits('http'));
    }

    public function testStreamOptionsAreUntouchedOnlyWithTheOptIn(): void
    {
        $options = ['http' => ['timeout' => 5, 'ignore_errors' => true]];

        $this->assertSame($options, RedirectPolicy::streamOptions(true, $options));
        $this->assertSame(
            ['max_redirects' => 1, 'ignore_errors' => false, 'timeout' => 5],
            RedirectPolicy::streamOptions(false, $options)['http'],
        );
    }

    /**
     * @param Closure(SSE): void $run
     *
     * @return array{string, string} What the client received, and what was logged
     */
    private function streamed(Closure $run): array
    {
        $out = '';
        $log = new Logger(null, 'debug', 'Y-m-d', true);
        ErrorReporter::setLogger($log);

        try {
            $run(new SSE(3000, static function (string $frame) use (&$out): void {
                $out .= $frame;
            }, static fn (): bool => false));
        } finally {
            ErrorReporter::setLogger(null);
        }

        return [$out, \implode("\n", \array_column($log->getBuffer(), 'message'))];
    }

    private function optIn(?string $value): void
    {
        Env::reset();
        unset($_ENV[self::OPT_IN], $_SERVER[self::OPT_IN]);
        \putenv($value === null ? self::OPT_IN : self::OPT_IN . '=' . $value);
    }

    /** Certificate verification stays on: the test certificate is the trust anchor. */
    private function client(): HttpClient
    {
        return HttpClient::create()->timeout(10)->withCurlOption(CURLOPT_CAINFO, self::$dir . '/cert.pem');
    }

    private function plainAuthority(): string
    {
        return \substr(self::$bases['http'], \strlen('http://'));
    }

    private function cleartext(): string
    {
        return self::$bases['http'] . '/landed';
    }

    /** An HTTPS URL, with a secret in its path and query, that redirects to $to. */
    private function redirect(string $to, int $status = 302): string
    {
        return self::$bases['https'] . self::SECRET_PATH . '&status=' . $status . '&to=' . \rawurlencode($to);
    }

    private function refusal(HttpClient $client, string $method, string $url): HttpTransportException
    {
        try {
            $client->send($method, $url);
        } catch (HttpTransportException $e) {
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
            $this->assertStringNotContainsString('t0k3n', $e->getMessage());

            return $e;
        }
        $this->fail('The request to plain HTTP was sent.');
    }

    /** @return list<string> Request lines */
    private function hits(string $scheme): array
    {
        $log = self::$dir . '/' . $scheme . '.log';

        return \is_file($log) ? (\file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /** @return array<string, mixed> What tests/fixtures/https-redirect/driver.php printed */
    private function drive(string $path, string $url, string $optIn = ''): array
    {
        // Quoted: in an unquoted INI value "~" is an operator, and a Windows temp path can hold one (RUNNER~1).
        $certificate = "'" . self::$dir . "/cert.pem'";
        $cmd = [
            \PHP_BINARY,
            '-d', 'curl.cainfo=' . $certificate,
            '-d', 'openssl.cafile=' . $certificate,
            __DIR__ . '/fixtures/https-redirect/driver.php',
            $path, $url, $optIn, self::$dir,
        ];
        $errors = self::$dir . '/driver.err';
        $process = \proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        \proc_close($process);

        $result = \json_decode($output, true);
        $this->assertIsArray($result, $output . (string) @\file_get_contents($errors));

        return $result;
    }
}
