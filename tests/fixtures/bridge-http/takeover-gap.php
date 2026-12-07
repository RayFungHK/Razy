<?php

/**
 * R1: two claimers of one nonce while a takeover runs, with the gap before the
 * takeover's unlink held open for 300 ms (a copy of FileNonceStore whose
 * `@\unlink($path)` sleeps first; no other change). Prints {"a": bool, "b": bool}.
 *
 * Order: an expired claim E exists; the test holds the lock; claimer A fails its
 * fast create and waits; E is removed (as a sweep does) and the lock released;
 * claimer B then claims on the fast path while A is in its takeover. A store that
 * removes a file it did not find expired lets both win.
 *
 * Usage: php takeover-gap.php <empty private directory>
 *
 * @license MIT
 */

declare(strict_types=1);

require \dirname(__DIR__, 2) . '/bootstrap.php';

function razy_test_gap_unlink(string $path): bool
{
    \usleep(300_000);

    return @\unlink($path);
}

$dir = $argv[1];
$source = (string) \file_get_contents(SYSTEM_ROOT . '/src/library/Razy/Bridge/NonceStore/FileNonceStore.php');
if (\substr_count($source, '@\unlink($path)') !== 1) {
    echo \json_encode(['error' => 'the takeover unlink was not found once']), "\n";
    exit(0);
}
$copy = $dir . '.FileNonceStore.php';
\file_put_contents($copy, \str_replace('@\unlink($path)', '@\razy_test_gap_unlink($path)', $source));
require $copy;
\unlink($copy);

$now = 1_800_000_000;
$id = 'k:gap';
$path = $dir . '/' . \hash('sha256', $id);
$store = static fn () => new Razy\Bridge\NonceStore\FileNonceStore($dir, 0, 5000);
$store()->claim($id, $now - 500, $now - 600); // E: an earlier claim, expired

$lock = \fopen($dir . '/.lock', 'c');
\flock($lock, \LOCK_EX);
$result = $dir . '.a';
$pid = \pcntl_fork();
if ($pid === 0) {
    \file_put_contents($result, $store()->claim($id, $now + 181, $now) ? '1' : '0');
    \posix_kill(\posix_getpid(), \SIGKILL);
}
\usleep(100_000);           // A failed its fast create (E exists) and waits for the lock
\unlink($path);             // a sweep removes E
\flock($lock, \LOCK_UN);
\usleep(100_000);           // A holds the lock now, inside its takeover
$b = $store()->claim($id, $now + 181, $now);
\pcntl_waitpid($pid, $status);
$a = \file_get_contents($result) === '1';
\unlink($result);
echo \json_encode(['a' => $a, 'b' => $b]), "\n";
