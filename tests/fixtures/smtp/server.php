<?php

declare(strict_types=1);

/**
 * A mail server for one connection, for MailerTest: `php server.php MODE LOG CERTIFICATE`.
 * It prints its port and keeps each line that it gets in LOG, those that came encrypted with "TLS " in front.
 */
[, $mode, $log, $certificate] = $argv;
$context = \stream_context_create(['ssl' => ['local_cert' => $certificate]]);
$server = \stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo \substr((string) \strrchr((string) \stream_socket_get_name($server, false), ':'), 1), "\n";

$client = \stream_socket_accept($server, 20);
\stream_set_timeout($client, 10);
// All lines of an answer in one packet, as real servers send them.
$say = static fn (string ...$lines) => \fwrite($client, \implode("\r\n", $lines) . "\r\n");
$say('220-mail.example.test', '220 ready');

$encrypted = '';
$next = [];
while (($line = \fgets($client)) !== false) {
    $line = \rtrim($line, "\r\n");
    \file_put_contents($log, $encrypted . $line . "\n", FILE_APPEND);
    if ($next === ['message'] && $line !== '.') {
        continue;
    }
    if ($next) {
        $say(\array_shift($next) === 'message' ? '250 queued' : ($next ? '334 UGFzc3dvcmQ6' : '235 welcome'));
    } elseif (\str_starts_with($line, 'EHLO') && $mode === 'busy') {
        $say('421 too busy');
        break;
    } elseif (\str_starts_with($line, 'EHLO')) {
        $say('250-mail.example.test', '250-SIZE 1000000', '250-STARTTLS', '250 AUTH LOGIN');
    } elseif ($line === 'STARTTLS' && $mode !== 'no-tls') {
        $say('220 go ahead', ...($mode === 'more-behind' ? ['250 not encrypted'] : []));
        if ($mode !== 'only-says-so') {
            $encrypted = @\stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) ? 'TLS ' : '';
        }
    } elseif ($line === 'AUTH LOGIN') {
        $next = ['name', 'password'];
        $say('334 VXNlcm5hbWU6');
    } elseif ($line === 'DATA') {
        $next = ['message'];
        $say('354 go ahead');
    } else {
        $say(\preg_match('/^(MAIL FROM|RCPT TO|QUIT)/', $line) ? '250 fine' : '502 unknown');
    }
}
