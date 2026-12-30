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
$message = false;
$next = []; // The answers to the lines that follow
while (($line = \fgets($client)) !== false) {
    $line = \rtrim($line, "\r\n");
    \file_put_contents($log, $encrypted . $line . "\n", FILE_APPEND);
    if ($message && $line !== '.') {
        continue;
    }
    if ($next) {
        $say(\array_shift($next));
        $message = false;
    } elseif (\str_starts_with($line, 'EHLO') && $mode === 'busy') {
        $say('421 too busy');
        break;
    } elseif (\str_starts_with($line, 'EHLO')) {
        $say('250-mail.example.test', '250-SIZE 1000000', '250-STARTTLS', '250 AUTH LOGIN XOAUTH2');
    } elseif ($line === 'STARTTLS' && $mode !== 'no-tls') {
        $say('220 go ahead', ...($mode === 'more-behind' ? ['250 not encrypted'] : []));
        if ($mode !== 'only-says-so') {
            $encrypted = @\stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) ? 'TLS ' : '';
        }
    } elseif ($line === 'AUTH LOGIN') {
        $next = ['334 UGFzc3dvcmQ6', '235 welcome'];
        $say('334 VXNlcm5hbWU6');
    } elseif ($line === 'AUTH XOAUTH2' && $mode !== 'no-token') {
        $next = match ($mode) {
            'refuses-token' => ['535 5.7.3 not you'],
            'says-why-first' => ['334 eyJzdGF0dXMiOiI0MDEifQ==', '535 5.7.8 not you'],
            default => ['235 welcome'],
        };
        $say('334 ');
    } elseif ($line === 'DATA' && $mode === 'slow-refuses') {
        $say('503 no recipient');
    } elseif ($line === 'DATA' && $mode === 'talks-on') {
        $say(...\array_fill(0, 20, '250 not yet'), ...['354 go ahead']);
    } elseif ($line === 'RCPT TO: <nobody@example.test>') {
        $say('550 no such user');
    } elseif (\str_starts_with($line, 'MAIL FROM') && \str_starts_with($mode, 'slow')) {
        \usleep(2500000);
        $say('250 fine');
    } elseif ($line === 'DATA') {
        $message = true;
        $next = [$mode === 'refuses-text' ? '554 not this one' : '250 queued'];
        $say('354 go ahead');
    } else {
        $say(\preg_match('/^(MAIL FROM|RCPT TO|QUIT)/', $line) ? '250 fine' : '502 unknown');
    }
}
