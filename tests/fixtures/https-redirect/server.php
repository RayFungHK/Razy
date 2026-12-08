<?php

/**
 * One-connection-at-a-time HTTP or HTTPS server for the redirect tests
 * (`php -S` has no TLS): `server.php <port> <log> [<pem with key and certificate>]`.
 *
 * `?to=<url>` answers a redirect there (`&status=`, default 302) with the body
 * "redirect-body"; anything else answers 200 "landed". Request lines are logged.
 */

[, $port, $log] = $argv;
$pem = $argv[3] ?? null;

$context = stream_context_create($pem !== null ? ['ssl' => ['local_cert' => $pem, 'verify_peer' => false]] : []);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    exit(1);
}

while (true) {
    $client = @stream_socket_accept($server, 3600);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 2);
    if ($pem !== null && @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($client);

        continue;
    }

    $line = (string) fgets($client);
    while (($header = fgets($client)) !== false && trim($header) !== '') {
    }
    if ($line === '') {
        fclose($client); // the readiness probe

        continue;
    }
    file_put_contents($log, $line, FILE_APPEND);

    [$method, $path] = explode(' ', $line) + ['', ''];
    parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
    [$status, $body, $location] = isset($query['to'])
        ? [(int) ($query['status'] ?? 302), 'redirect-body', 'Location: ' . $query['to'] . "\r\n"]
        : [200, 'landed', ''];

    fwrite($client, "HTTP/1.1 {$status} X\r\n{$location}Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n"
        . ($method === 'HEAD' ? '' : $body));
    fclose($client);
}
