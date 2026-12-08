<?php

declare(strict_types=1);

namespace Razy\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\BridgeSignature;
use Razy\Env;
use Razy\Exception\PackageIntegrityException;
use Razy\Http\HttpClient;
use Razy\Http\HttpTransportException;
use Razy\PackageManager;
use Razy\PackageSignature;
use Razy\PackageVerifier;
use Razy\RepoInstaller;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * There is no global env(): the helper is Razy\env(), a wrapper over Env::get().
 * Library code that asked for the global one never saw its variable, or threw.
 */
#[CoversClass(HttpClient::class)]
#[CoversClass(PackageVerifier::class)]
#[CoversClass(RepoInstaller::class)]
#[CoversClass(BridgeSignature::class)]
#[CoversClass(PackageSignature::class)]
final class EnvLookupTest extends TestCase
{
    private const OPT_IN = 'RAZY_ALLOW_INSECURE_TRANSPORT';

    private const NAMES = [self::OPT_IN, 'RAZY_BRIDGE_SECRET', PackageSignature::ENV_PUBKEY, PackageSignature::ENV_SIGNKEY];

    /** @var array<string, array{array<string, mixed>, array<string, mixed>, string|false}> */
    private array $saved = [];

    private bool $flag = false;

    protected function setUp(): void
    {
        Env::reset();
        foreach (self::NAMES as $name) {
            $this->saved[$name] = [
                \array_intersect_key($_ENV, [$name => true]),
                \array_intersect_key($_SERVER, [$name => true]),
                \getenv($name),
            ];
            $this->clear($name);
        }
        $this->flag = PackageManager::$allowInsecureTransport;
        PackageManager::$allowInsecureTransport = false;
    }

    protected function tearDown(): void
    {
        Env::reset();
        foreach ($this->saved as $name => [$env, $server, $process]) {
            $this->clear($name);
            $_ENV += $env;
            $_SERVER += $server;
            if ($process !== false) {
                \putenv("{$name}={$process}");
            }
        }
        PackageManager::$allowInsecureTransport = $this->flag;
    }

    /** @return iterable<string, array{string|null, bool}> */
    public static function optInValues(): iterable
    {
        yield 'unset' => [null, false];
        foreach (['', '0', 'false', 'FALSE', '(false)', 'null', '(null)', 'empty', '(empty)'] as $value) {
            yield "'{$value}' refuses" => [$value, false];
        }
        // "1" is the documented value. The cast also lets any other non-empty text through, "no" and "off" included.
        foreach (['1', 'true', 'TRUE', '(true)', 'yes', 'no', 'off'] as $value) {
            yield "'{$value}' allows" => [$value, true];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function sources(): iterable
    {
        yield 'process environment' => ['putenv'];
        yield '$_ENV' => ['env'];
        yield '$_SERVER' => ['server'];
        yield '.env file' => ['file'];
    }

    #[DataProvider('optInValues')]
    public function testHttpClientGate(?string $value, bool $allowed): void
    {
        $this->set(self::OPT_IN, $value);

        $this->assertSame($allowed, $this->clientAccepts('http://mirror.example/a.zip'));
        $this->assertTrue($this->clientAccepts('https://mirror.example/a.zip'));
    }

    #[DataProvider('optInValues')]
    public function testPackageVerifierGate(?string $value, bool $allowed): void
    {
        $this->set(self::OPT_IN, $value);

        $this->assertSame($allowed, PackageVerifier::insecureTransportAllowed());

        if (!$allowed) {
            $this->expectException(PackageIntegrityException::class);
        }
        PackageVerifier::assertSecureUrl('http://mirror.example/a.phar');
    }

    #[DataProvider('optInValues')]
    public function testArchiveInstallOverPlainHttp(?string $value, bool $allowed): void
    {
        $this->set(self::OPT_IN, $value);

        $errors = $this->installErrors('http://127.0.0.1:' . $this->closedPort() . '/module.zip');

        $this->assertCount(1, $errors);
        // Allowed means past both gates: the closed port is what fails.
        $this->assertStringStartsWith($allowed ? 'Download failed' : 'Insecure distribution URL rejected', $errors[0][0]);
        if ($allowed) {
            $this->assertStringStartsWith('HTTP transport failure', $errors[0][1]);
        }
    }

    public function testDefaultArchiveInstallReachesTheTransport(): void
    {
        $errors = $this->installErrors('https://127.0.0.1:' . $this->closedPort() . '/module.zip');

        $this->assertCount(1, $errors);
        $this->assertSame('Download failed', $errors[0][0]);
    }

    #[DataProvider('sources')]
    public function testOptInIsReadFromEverySource(string $source): void
    {
        $this->setIn($source, self::OPT_IN, '1');

        $this->assertTrue(PackageVerifier::insecureTransportAllowed());
        $this->assertTrue($this->clientAccepts('http://mirror.example/a.zip'));
    }

    #[DataProvider('sources')]
    public function testSigningKeysAreReadFromEverySource(string $source): void
    {
        $pair = PackageSignature::generate();
        $this->setIn($source, PackageSignature::ENV_PUBKEY, $pair['public']);
        $this->setIn($source, PackageSignature::ENV_SIGNKEY, $pair['secret']);

        $this->assertSame($pair['public'], PackageSignature::resolvePublicKey());
        $this->assertSame($pair['secret'], PackageSignature::resolveSigningSecret());
    }

    /** Razy\env() casts these words; a secret must not be. */
    public function testBridgeSecretIsReadAsWritten(): void
    {
        foreach (['true', 'false', 'null', 'empty', '0'] as $secret) {
            $this->set('RAZY_BRIDGE_SECRET', $secret);

            $this->assertSame($secret, BridgeSignature::secretFromEnv());
            $this->assertTrue(BridgeSignature::isEnabled());
        }

        $this->set('RAZY_BRIDGE_SECRET', '');
        $this->assertFalse(BridgeSignature::isEnabled());
    }

    public function testNoSourceFileAsksForAGlobalEnvFunction(): void
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SYSTEM_ROOT . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Comments are stripped. Matches \env( and function_exists('env'), not \Razy\env( or Env::get(.
            if (\preg_match('/(?<![\w\\\])\\\env\s*\(|function_exists\(\s*[\'"]\\\?env[\'"]/', \php_strip_whitespace($file->getPathname()))) {
                $found[] = $file->getFilename();
            }
        }

        $this->assertSame([], $found);
    }

    private function clear(string $name): void
    {
        unset($_ENV[$name], $_SERVER[$name]);
        \putenv($name);
    }

    private function set(string $name, ?string $value): void
    {
        $this->clear($name);
        if ($value !== null) {
            \putenv("{$name}={$value}");
        }
    }

    private function setIn(string $source, string $name, string $value): void
    {
        if ($source === 'env') {
            $_ENV[$name] = $value;
        } elseif ($source === 'server') {
            $_SERVER[$name] = $value;
        } elseif ($source === 'putenv') {
            \putenv("{$name}={$value}");
        } else {
            $path = (string) \tempnam(\sys_get_temp_dir(), 'razy_env_');
            try {
                \file_put_contents($path, "{$name}={$value}\n");
                Env::load($path);
            } finally {
                \unlink($path);
            }
        }
    }

    private function clientAccepts(string $url): bool
    {
        $probe = new class() extends HttpClient {
            public function probe(string $url): void
            {
                $this->assertSecureTransport($url);
            }
        };

        try {
            $probe->probe($url);
        } catch (HttpTransportException) {
            return false;
        }

        return true;
    }

    /** @return list<array<int, mixed>> */
    private function installErrors(string $url): array
    {
        $errors = [];
        $installer = new RepoInstaller($url, \sys_get_temp_dir() . '/razy_env_unused', static function (string $type, mixed ...$data) use (&$errors): void {
            if ($type === RepoInstaller::TYPE_ERROR) {
                $errors[] = $data;
            }
        });

        $this->assertFalse($installer->install());

        return $errors;
    }

    private function closedPort(): int
    {
        $server = \stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) \stream_socket_get_name($server, false);
        \fclose($server);

        return (int) \substr((string) \strrchr($name, ':'), 1);
    }
}
