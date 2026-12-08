<?php

declare(strict_types=1);

namespace Razy\Tests;

use AppendIterator;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\ArchiveSafety;
use Razy\BridgeSignature;
use Razy\Cache\CacheInterface;
use Razy\Contract\DistributorInterface;
use Razy\Contract\PackageTransportInterface;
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
use ReflectionProperty;

/**
 * There is no global env(): the helper is Razy\env(), a wrapper over Env::get().
 * Library code that asked for the global one never saw its variable, or threw.
 */
#[CoversClass(ArchiveSafety::class)]
#[CoversClass(HttpClient::class)]
#[CoversClass(PackageVerifier::class)]
#[CoversClass(PackageManager::class)]
#[CoversClass(RepoInstaller::class)]
#[CoversClass(BridgeSignature::class)]
#[CoversClass(PackageSignature::class)]
final class EnvLookupTest extends TestCase
{
    private const OPT_IN = 'RAZY_ALLOW_INSECURE_TRANSPORT';

    private const OAUTH_NAMES = ['RAZY_OAUTH_STATE_SECRET', 'RAZY_TEST_OAUTH_ID', 'RAZY_TEST_OAUTH_SECRET'];

    private const NAMES = [self::OPT_IN, 'RAZY_BRIDGE_SECRET', PackageSignature::ENV_PUBKEY, PackageSignature::ENV_SIGNKEY, ...self::OAUTH_NAMES];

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
        $refused = ['', '0', 'false', 'FALSE', '(false)', 'null', '(null)', 'empty', '(empty)', 'no', 'off', 'yes', 'on', '(true)', ' 1', 'true ', '2', '01', 'enabled'];
        foreach ($refused as $value) {
            yield "'{$value}' refuses" => [$value, false];
        }
        foreach (['1', 'true', 'TRUE', 'True'] as $value) {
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

    #[DataProvider('optInValues')]
    public function testPackageManagerDistUrlGate(?string $value, bool $allowed): void
    {
        $this->set(self::OPT_IN, $value);
        $errors = [];

        $this->assertSame($allowed, $this->packageManager($errors)->validate());
        $this->assertCount($allowed ? 0 : 1, $errors);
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

    #[DataProvider('sources')]
    public function testBridgeSecretIsReadFromEverySource(string $source): void
    {
        $this->setIn($source, 'RAZY_BRIDGE_SECRET', 'from-source');

        $this->assertSame('from-source', BridgeSignature::secretFromEnv());
    }

    /** An empty .env placeholder must not switch enforcement off for a secret set after boot. */
    public function testBridgeSecretSetInEnvAfterBootWinsOverTheEnvFile(): void
    {
        $this->setIn('file', 'RAZY_BRIDGE_SECRET', '');
        $this->assertFalse(BridgeSignature::isEnabled());

        $_ENV['RAZY_BRIDGE_SECRET'] = 'set-after-boot';

        $this->assertSame('set-after-boot', BridgeSignature::secretFromEnv());
        $this->assertFalse(BridgeSignature::verifyMeta('dist', 'vendor/module', 'command', [], []), 'an unsigned call is refused');
    }

    #[DataProvider('sources')]
    public function testOAuthFlowReadsItsVariablesFromEverySource(string $source): void
    {
        foreach (self::OAUTH_NAMES as $name) {
            $this->setIn($source, $name, 'null');
        }
        $factory = require SYSTEM_ROOT . '/modules/oauth/default/controller/support/flow.php';

        $bundle = $factory(['providers' => ['github' => [
            'enabled' => true,
            'client_id_env' => 'RAZY_TEST_OAUTH_ID',
            'client_secret_env' => 'RAZY_TEST_OAUTH_SECRET',
            'redirect_uri' => 'https://app.example/callback',
        ]]], $this->createStub(CacheInterface::class));

        // The factory throws without a state secret; the words are not cast.
        $config = ($bundle['configFor'])('github');
        $this->assertSame('null', $config->clientId);
        $this->assertSame('null', $config->clientSecret);
    }

    public function testNoSourceFileAsksForAGlobalEnvFunction(): void
    {
        $found = [];
        $files = new AppendIterator();
        foreach (['/src', '/modules'] as $root) {
            $files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SYSTEM_ROOT . $root, FilesystemIterator::SKIP_DOTS)));
        }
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

    /** @param list<array<int, mixed>> $errors */
    private function packageManager(array &$errors): PackageManager
    {
        $distributor = $this->createStub(DistributorInterface::class);
        $distributor->method('getCode')->willReturn('razy_env_test');

        // The locked version is newer than the offered one, so a URL that passes the gate downloads nothing.
        $manager = new PackageManager($distributor, 'vendor/package', '*', static function (string $type, mixed ...$data) use (&$errors): void {
            $errors[] = $data;
        }, $this->createStub(PackageTransportInterface::class));
        (new ReflectionProperty($manager, 'status'))->setValue($manager, PackageManager::STATUS_READY);
        (new ReflectionProperty($manager, 'package'))->setValue($manager, [
            'dist' => ['url' => 'http://mirror.example/a.zip'],
            'version_normalized' => '0.0.0.0',
            'require' => [],
        ]);

        return $manager;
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
