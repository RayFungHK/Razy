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

/**
 * R1: nonces as files in one directory, shared by every process on one host.
 *
 * A claim creates `<dir>/<sha256(id)>` with mode 'x' (O_CREAT|O_EXCL), which the
 * filesystem makes atomic: of two processes claiming the same nonce, exactly one
 * wins. The file holds its expiry time. A file that exists but is empty is a
 * claim still being written and counts as used (fail closed). Expired files are
 * replaced on the next claim of the same id, and swept now and then
 * (on average once every `$sweepEvery` claims).
 *
 * Use a local directory (not NFS: O_EXCL is not reliable there), outside the
 * web root, writable only by the PHP user. Several hosts share
 * {@see RedisNonceStore} instead.
 */
final class FileNonceStore implements NonceStoreInterface
{
    public function __construct(private readonly string $directory, private readonly int $sweepEvery = 1000)
    {
    }

    /**
     * Whether a claim file is past its expiry. Empty or unreadable = still in use.
     */
    private static function expired(string $path, int $now): bool
    {
        $content = @\file_get_contents($path);
        if (!\is_string($content) || !\ctype_digit($content)) {
            return false;
        }

        return (int) $content <= $now;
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
        if (!self::expired($path, $now)) {
            return false;
        }
        // an expired claim of the same id: take it over (one winner again, through O_EXCL)
        @\unlink($path);

        return $this->create($path, $expiresAt);
    }

    /**
     * Remove the files whose expiry has passed.
     *
     * @return int How many were removed
     */
    public function sweep(int $now): int
    {
        $removed = 0;
        foreach (\glob($this->directory . \DIRECTORY_SEPARATOR . \str_repeat('?', 64)) ?: [] as $file) {
            if (self::expired($file, $now) && @\unlink($file)) {
                ++$removed;
            }
        }

        return $removed;
    }

    private function create(string $path, int $expiresAt): bool
    {
        $handle = @\fopen($path, 'x');
        if ($handle === false) {
            return false;
        }
        $written = \fwrite($handle, (string) $expiresAt);
        \fclose($handle);
        if ($written === false) {
            throw new NonceStoreException('A nonce file could not be written.');
        }

        return true;
    }

    private function maybeSweep(int $now): void
    {
        if ($this->sweepEvery > 0 && \random_int(1, $this->sweepEvery) === 1) {
            $this->sweep($now);
        }
    }
}
