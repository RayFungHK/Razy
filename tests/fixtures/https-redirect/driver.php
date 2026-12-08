<?php

/**
 * Runs one outbound path in its own process, so that the test certificate can be
 * trusted through `-d curl.cainfo=` / `-d openssl.cafile=` (neither can be set at
 * run time): `driver.php <path> <url> <opt-in value> <work dir>`. Prints JSON.
 */

use Razy\Error\ErrorReporter;
use Razy\Http\RedirectPolicy;
use Razy\Logger;
use Razy\Package\PackageRunner;
use Razy\PackageManager\HttpTransport;
use Razy\RepoInstaller;
use Razy\SSE;
use Razy\SSE\StreamProxy;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $path, $url, $optIn, $work] = $argv;
putenv('RAZY_ALLOW_INSECURE_TRANSPORT=' . $optIn);
unset($_ENV['RAZY_ALLOW_INSECURE_TRANSPORT'], $_SERVER['RAZY_ALLOW_INSECURE_TRANSPORT']);

$result = [];
switch ($path) {
    case 'stream-proxy':
    case 'stream-proxy-instance-opt-in':
        $log = new Logger(null, 'debug', 'Y-m-d', true);
        ErrorReporter::setLogger($log);
        $out = '';
        $sse = new SSE(3000, static function (string $frame) use (&$out): void {
            $out .= $frame;
        }, static fn (): bool => false);
        $proxy = new StreamProxy($sse);
        if ($path === 'stream-proxy-instance-opt-in') {
            $proxy->allowInsecureTransport();
        }
        $result['result'] = $proxy->relay($url, timeout: 10);
        $result['out'] = $out;
        $result['log'] = implode("\n", array_column($log->getBuffer(), 'message'));

        break;

    case 'repo-installer':
        $errors = [];
        $installer = new RepoInstaller($url, $work . '/module', static function (string $type, mixed ...$data) use (&$errors): void {
            if ($type === RepoInstaller::TYPE_ERROR) {
                $errors[] = implode(' | ', $data);
            }
        });
        $result['result'] = $installer->install();
        $result['errors'] = $errors;

        break;

    case 'transport':
        $result['result'] = (new HttpTransport())->download($url, $work . '/artifact');
        $result['saved'] = (string) @file_get_contents($work . '/artifact');

        break;

    case 'healthcheck':
        $runner = (new ReflectionClass(PackageRunner::class))->newInstanceWithoutConstructor();
        $result['result'] = (new ReflectionMethod(PackageRunner::class, 'httpCheck'))->invoke($runner, $url);

        break;

    case 'stream-wrapper':
        // What the curl-less fallback of the `install` command does.
        $options = RedirectPolicy::streamOptions($optIn === '1', stream_context_get_options(stream_context_get_default()));
        $result['result'] = @file_get_contents($url, false, stream_context_create($options));

        break;
}

echo json_encode($result);
