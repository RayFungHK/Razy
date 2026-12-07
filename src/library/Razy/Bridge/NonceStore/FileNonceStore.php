<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace Razy\Bridge\NonceStore;

use Razy\Exception\ConfigurationException;

/**
 * R1: nonces as files in one directory, shared by every process on one host.
 *
 * A first claim creates `<dir>/<sha256(id)>` with mode 'x' (O_CREAT|O_EXCL), which
 * the filesystem makes atomic: of two processes claiming the same nonce, exactly
 * one wins. The file holds `<expiry>\n`. Only a file in exactly that form can be
 * expired; an empty, cut-short or unreadable file counts as used (fail closed).
 *
 * Removing a file (taking over an expired claim, or a sweep) happens only while
 * holding an exclusive lock on `<dir>/.lock` (mode 0600, waited for at most
 * $lockWaitMs, then the store fails closed). Under the lock a claim file cannot
 * vanish (only lock holders remove one) or be replaced (O_EXCL fails while it
 * exists), so the file read under the lock is the file removed: a takeover
 * removes only a file it found expired, and when it finds no file it only
 * creates. A malformed file is swept only once its mtime is older than
 * {@see STALE_SECONDS}. A sweep after a written claim is best effort.
 *
 * Use a local directory (not NFS: O_EXCL and flock are not reliable there),
 * outside the web root, writable only by the PHP user (a world-writable
 * directory is refused). Several hosts share {@see RedisNonceStore} instead.
 */
final class FileNonceStore implements NonceStoreInterface
{
    /** A malformed claim file older than this (by mtime) is swept: longer than any window (3 x 300 s skew + 1) */
    public const STALE_SECONDS = 3600;

    private const LOCK_FILE = '.lock';

    private readonly string $directory;

    /**
     * @param string $directory Absolute path of an existing directory, not the filesystem root, not world-writable
     * @param int $sweepEvery Sweep on average once every this many claims (0 = never; call sweep() yourself)
     * @param int $lockWaitMs Longest wait for the directory lock (1-60000 ms); then the claim fails closed
     *
     * @throws ConfigurationException On an empty, relative, missing, root or world-writable directory, or a bad wait
     */
    public function __construct(string $directory, private readonly int $sweepEvery = 1000, private readonly int $lockWaitMs = 2000)
    {
        $real = $directory === '' ? false : \realpath($directory);
        $absolute = \str_starts_with($directory, '/') || \preg_match('/^[A-Za-z]:[\\\\\/]/', $directory) === 1;
        if ($real === false || !$absolute || !\is_dir($real) || \dirname($real) === $real) {
            throw new ConfigurationException('The nonce directory must be an existing absolute directory other than the filesystem root.');
        }
        if (\DIRECTORY_SEPARATOR === '/' && ((int) \fileperms($real) & 0o002) !== 0) {
            throw new ConfigurationException('The nonce directory must not be world-writable.');
        }
        if ($lockWaitMs < 1 || $lockWaitMs > 60_000) {
            throw new ConfigurationException('The nonce lock wait must be 1-60000 ms.');
        }
        $this->directory = $real;
    }

    /**
     * Whether a claim file holds `<expiry>\n` with the expiry passed. Anything else = still in use.
     */
    private static function expired(string $path, int $now): bool
    {
        $content = @\file_get_contents($path);
        if (!\is_string($content) || !\preg_match('/^[0-9]{1,12}\n$/D', $content)) {
            return false;
        }

        return (int) $content <= $now;
    }

    /**
     * Whether a file that is not `<expiry>\n` is older than any window.
     */
    private static function stale(string $path, int $now): bool
    {
        $content = @\file_get_contents($path);
        $mtime = @\filemtime($path);

        return \is_string($content) && !\preg_match('/^[0-9]{1,12}\n$/D', $content) && $mtime !== false && $mtime < $now - self::STALE_SECONDS;
    }

    public function claim(string $id, int $expiresAt, int $now): bool
    {
        $path = $this->directory . \DIRECTORY_SEPARATOR . \hash('sha256', $id);
        if ($this->create($path, $expiresAt)) {
            $this->maybeSweep($now);

            return true;
        }

        return $this->locked(fn (): bool => $this->takeOver($path, $expiresAt, $now));
    }

    /**
     * Remove expired claims, and malformed ones older than STALE_SECONDS.
     *
     * @return int How many were removed
     */
    public function sweep(int $now): int
    {
        return $this->locked(function () use ($now): int {
            $removed = 0;
            foreach (\glob($this->directory . \DIRECTORY_SEPARATOR . \str_repeat('?', 64)) ?: [] as $file) {
                if ((self::expired($file, $now) || self::stale($file, $now)) && @\unlink($file)) {
                    ++$removed;
                }
            }

            return $removed;
        });
    }

    /**
     * Under the lock: replace the claim file only when it exists and is expired; with no file, only create.
     *
     * @throws NonceStoreException When the store cannot remove or write the claim
     */
    private function takeOver(string $path, int $expiresAt, int $now): bool
    {
        \clearstatcache(true, $path);
        if (\is_file($path)) {
            if (!self::expired($path, $now)) {
                return false;
            }
            if (!@\unlink($path)) {
                throw new NonceStoreException('An expired nonce file could not be removed.');
            }
        }
        if ($this->create($path, $expiresAt)) {
            return true;
        }
        \clearstatcache(true, $path);
        if (\is_file($path)) {
            return false; // a fresh claim (no lock needed) won the gap: this one lost
        }

        throw new NonceStoreException('The nonce directory is not writable.');
    }

    /**
     * @throws NonceStoreException When the claim file was created but not written in full
     */
    private function create(string $path, int $expiresAt): bool
    {
        $handle = @\fopen($path, 'x');
        if ($handle === false) {
            return false;
        }
        @\chmod($path, 0o600);
        $line = $expiresAt . "\n";
        $written = \fwrite($handle, $line);
        if (!\fclose($handle) || $written !== \strlen($line)) {
            // the file stays: a short claim is read as used, never as expired
            throw new NonceStoreException('A nonce file could not be written in full.');
        }

        return true;
    }

    /**
     * Run $work while holding the directory's exclusive lock.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     *
     * @throws NonceStoreException When the lock cannot be taken
     */
    private function locked(callable $work): mixed
    {
        $file = $this->directory . \DIRECTORY_SEPARATOR . self::LOCK_FILE;
        $lock = @\fopen($file, 'c');
        if ($lock === false) {
            throw new NonceStoreException('The nonce directory lock could not be opened.');
        }
        @\chmod($file, 0o600);
        $deadline = \hrtime(true) + $this->lockWaitMs * 1_000_000;
        while (!\flock($lock, \LOCK_EX | \LOCK_NB)) {
            if (\hrtime(true) >= $deadline) {
                \fclose($lock);

                throw new NonceStoreException('The nonce directory lock was not free in time.');
            }
            \usleep(2000);
        }
        try {
            return $work();
        } finally {
            \flock($lock, \LOCK_UN);
            \fclose($lock);
        }
    }

    private function maybeSweep(int $now): void
    {
        if ($this->sweepEvery > 0 && \random_int(1, $this->sweepEvery) === 1) {
            try {
                $this->sweep($now);
            } catch (NonceStoreException) {
                // the claim is written: a failed sweep must not refuse a valid call (the next one retries)
            }
        }
    }
}
