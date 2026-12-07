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
 * holding an exclusive lock on `<dir>/.lock`, and the file is read again under the
 * lock, so no process can remove a claim another one has just made. A malformed
 * file is swept only once its mtime is older than {@see STALE_SECONDS}.
 *
 * Use a local directory (not NFS: O_EXCL and flock are not reliable there),
 * outside the web root, writable only by the PHP user. Several hosts share
 * {@see RedisNonceStore} instead.
 */
final class FileNonceStore implements NonceStoreInterface
{
    /** A malformed claim file older than this (by mtime) is swept: longer than any window (3 x 300 s skew + 1) */
    public const STALE_SECONDS = 3600;

    private const LOCK_FILE = '.lock';

    private readonly string $directory;

    /**
     * @param string $directory Absolute path of an existing directory, not the filesystem root
     * @param int $sweepEvery Sweep on average once every this many claims (0 = never; call sweep() yourself)
     *
     * @throws ConfigurationException On an empty, relative, missing or root directory
     */
    public function __construct(string $directory, private readonly int $sweepEvery = 1000)
    {
        $real = $directory === '' ? false : \realpath($directory);
        $absolute = \str_starts_with($directory, '/') || \preg_match('/^[A-Za-z]:[\\\\\/]/', $directory) === 1;
        if ($real === false || !$absolute || !\is_dir($real) || \dirname($real) === $real) {
            throw new ConfigurationException('The nonce directory must be an existing absolute directory other than the filesystem root.');
        }
        $this->directory = $real;
    }

    /**
     * Whether a claim file exists and is not expired (read again under the lock).
     */
    private static function live(string $path, int $now): bool
    {
        \clearstatcache(true, $path);

        return \is_file($path) && !self::expired($path, $now);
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
        if (!\is_file($path)) {
            throw new NonceStoreException('The nonce directory is not writable.');
        }

        return $this->locked(function () use ($path, $expiresAt, $now): bool {
            if (self::live($path, $now)) {
                return false;
            }
            @\unlink($path);

            // a fresh claim may win the gap between unlink and create (O_EXCL): then this one lost
            return $this->create($path, $expiresAt);
        });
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
        $lock = @\fopen($this->directory . \DIRECTORY_SEPARATOR . self::LOCK_FILE, 'c');
        if ($lock === false || !\flock($lock, \LOCK_EX)) {
            throw new NonceStoreException('The nonce directory lock could not be taken.');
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
            $this->sweep($now);
        }
    }
}
