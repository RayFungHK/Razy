<?php

/**
 * A throw-away Razy install served by a phar built from this checkout's src/.
 *
 * The phar is built once per test class into the temp directory; the tracked
 * Razy.phar is never read or written. serve() runs main.php's worker loop in a
 * child `php`: the entry script defines the one function FrankenPHP provides.
 * The site is one module, as a dist (`demo`) or as a standalone app.
 *
 * This file is part of Razy.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

trait PharInstallTrait
{
    private static string $base = '';

    private string $root = '';

    public static function setUpBeforeClass(): void
    {
        self::$base = \sys_get_temp_dir() . '/razy-phar-' . \bin2hex(\random_bytes(6));
        \mkdir(self::$base);
        $build = '$p = new Phar($argv[1]); $p->buildFromDirectory($argv[2]); $p->setStub($p->createDefaultStub("main.php"));';
        [$code, $output] = self::execute([\PHP_BINARY, '-d', 'phar.readonly=0', '-r', $build, self::$base . '/Razy.phar', \dirname(__DIR__) . '/src'], self::$base);
        self::assertSame(0, $code, $output);
    }

    public static function tearDownAfterClass(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir(self::$base);
    }

    protected function setUp(): void
    {
        $this->root = \realpath(self::$base) . '/' . \bin2hex(\random_bytes(4));
        \mkdir($this->root);
        \copy(self::$base . '/Razy.phar', $this->root . '/Razy.phar');
    }

    /**
     * @param list<string> $cmd
     * @param array<string, string> $env added to this process's environment
     *
     * @return array{int, string} exit code, stdout and stderr
     */
    private static function execute(array $cmd, string $cwd, array $env = []): array
    {
        $log = $cwd . '/output';
        $proc = \proc_open($cmd, [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $cwd, $env + \getenv());
        self::assertIsResource($proc);
        $code = \proc_close($proc);

        return [$code, (string) \file_get_contents($log)];
    }

    /**
     * The `demo` dist with the module `acme/hello`.
     *
     * @param array<string, string> $handlers closure name => PHP body
     * @param array<string, mixed> $config more dist.php keys
     */
    private function installDist(string $controller, array $handlers, array $config = []): void
    {
        $module = $this->root . '/sites/demo/acme/hello';
        $this->writeModule($module . '/default', 'hello', $controller, $handlers);
        \file_put_contents($this->root . '/sites.inc.php', "<?php\nreturn ['domains' => ['localhost' => ['/' => 'demo']], 'alias' => []];\n");
        \file_put_contents($this->root . '/sites/demo/dist.php', '<?php return ' . \var_export($config + ['dist' => 'demo', 'modules' => ['*' => ['acme/hello' => 'default']]], true) . ';');
        \file_put_contents($module . '/module.php', "<?php\nreturn ['module_code' => 'acme/hello', 'author' => 'test', 'description' => 'test'];\n");
        \file_put_contents($module . '/default/package.php', "<?php\nreturn ['alias' => 'hello'];\n");
    }

    /**
     * @param array<string, string> $handlers closure name => PHP body
     */
    private function installStandalone(string $controller, array $handlers): void
    {
        $this->writeModule($this->root . '/standalone', 'app', $controller, $handlers);
    }

    /**
     * @param array<string, string> $handlers
     */
    private function writeModule(string $dir, string $class, string $controller, array $handlers): void
    {
        @\mkdir($dir . '/controller', 0o777, true);
        \file_put_contents($dir . "/controller/{$class}.php", $controller);
        foreach ($handlers as $name => $body) {
            \file_put_contents($dir . "/controller/{$class}.{$name}.php", "<?php\nreturn function (): void {\n    {$body}\n};\n");
        }
    }

    /**
     * Serve the paths in one worker process.
     *
     * @param list<string> $paths
     *
     * @return list<int> the status of each request
     */
    private function serve(array $paths): array
    {
        \file_put_contents($this->root . '/worker.php', <<<'PHP'
            <?php
            [, $phar, $requests, $out] = $argv;
            $GLOBALS['queue'] = json_decode($requests, true);
            $GLOBALS['answers'] = [];
            $GLOBALS['base'] = array_diff_key($_SERVER, ['argv' => 1, 'argc' => 1]);
            function frankenphp_handle_request(callable $handler): bool
            {
                $path = array_shift($GLOBALS['queue']);
                $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1'] + $GLOBALS['base'];
                Razy\Http\Headers::startCapture();
                $handler();
                $GLOBALS['answers'][] = Razy\Http\Headers::stopCapture()['status'];

                return [] !== $GLOBALS['queue'];
            }
            foreach (['CLI_MODE' => false, 'WEB_MODE' => true, 'WORKER_MODE' => true, 'RELATIVE_ROOT' => '', 'HOSTNAME' => 'localhost', 'PORT' => 80, 'SITE_URL_ROOT' => 'http://localhost', 'RAZY_URL_ROOT' => 'http://localhost'] as $name => $value) {
                define($name, $value);
            }
            require $phar;
            file_put_contents($out, json_encode($GLOBALS['answers']));
            PHP);
        @\unlink($this->root . '/answers');
        [$code, $output] = self::execute([\PHP_BINARY, $this->root . '/worker.php', $this->root . '/Razy.phar', (string) \json_encode($paths), $this->root . '/answers'], $this->root);
        self::assertSame(0, $code, $output);
        self::assertFileExists($this->root . '/answers', $output);

        return \json_decode((string) \file_get_contents($this->root . '/answers'), true);
    }

    /**
     * How often the site wrote each of these lines to its `log`.
     *
     * @return array<string, int>
     */
    private function logged(string ...$lines): array
    {
        $log = \is_file($this->root . '/log') ? \array_count_values(\file($this->root . '/log', \FILE_IGNORE_NEW_LINES)) : [];

        return \array_combine($lines, \array_map(static fn (string $line): int => $log[$line] ?? 0, $lines));
    }
}
