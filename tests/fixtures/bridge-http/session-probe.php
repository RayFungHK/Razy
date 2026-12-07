<?php

/**
 * R1: one request through a real dist with WEB_MODE on, so setSession() really calls
 * session_start(). Prints {"status": session_status()} as the last line.
 *
 * Usage: php session-probe.php <dist> <path> <remount 0|1> <session dir>
 *
 * @license MIT
 */

declare(strict_types=1);

\define('WEB_MODE', true);
require \dirname(__DIR__, 2) . '/bootstrap.php';

use Razy\Application;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Distributor;
use Razy\Domain;

[, $dist, $path, $remount, $sessionDir] = $argv;
\ini_set('session.save_path', $sessionDir);
$verifier = new HttpVerifier([new BridgeKey('k-1', \str_repeat('s', 32), 'worker-a', [])], new ArrayNonceStore());
$GLOBALS['r1_endpoint'] = new HttpEndpoint($verifier);
if ($remount === '1') {
    $GLOBALS['r1_remount'] = new HttpEndpoint($verifier, '/old/bridge');
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'bridge.example.test';
$_SERVER['REQUEST_URI'] = $path;

\ob_start();
try {
    $domain = new Domain(new Application(), 'bridge.example.test', '', ['/' => $dist]);
    $distributor = new Distributor($dist, '*', $domain, '/', $path);
    $distributor->initialize();
    $distributor->matchRoute();
} finally {
    \ob_end_clean();
}
echo "\n", \json_encode(['status' => \session_status()]), "\n";
