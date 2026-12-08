<?php

// Router for the local server of HttpClientTransferTest (`php -S ... router.php`).
// Every request is appended to hits.log in the document root, so a test can say
// what this server did and did not receive.

$path = \parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

\file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/hits.log', \json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'body' => \file_get_contents('php://input'),
]) . "\n", FILE_APPEND | LOCK_EX);

$size = (int) ($_GET['size'] ?? 0);

switch ($path) {
    case '/redirect':
        \http_response_code((int) ($_GET['status'] ?? 302));
        \header('Location: ' . ($_GET['to'] ?? '/landed'));
        echo \str_repeat('r', $size);
        break;
    case '/sized':
        \header('Content-Length: ' . $size);
        echo \str_repeat('x', $size);
        break;
    case '/gzip':
        $packed = \gzencode(\str_repeat('x', $size), 9);
        \header('Content-Encoding: gzip');
        \header('Content-Length: ' . \strlen($packed));
        echo $packed;
        break;
    case '/endless':
        // No Content-Length; keeps writing until the client goes away (10 s at most).
        while (\ob_get_level() > 0) {
            \ob_end_flush();
        }
        for ($until = \microtime(true) + 10; \microtime(true) < $until;) {
            echo \str_repeat('x', 8192);
            \flush();
            \usleep(1000);
        }
        break;
    default:
        echo 'landed';
}
