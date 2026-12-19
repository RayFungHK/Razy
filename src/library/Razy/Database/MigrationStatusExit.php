<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Exit code of `migrate <dist> --status` (RZ-G1 status).
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Database;

/**
 * The exit-code rule of `migrate <dist> --status [--check]`, in priority order:
 *
 *  - 1 (ATTENTION): at least one module needs attention: checksum drift, a
 *    module whose database config cannot be read or connected, or a status
 *    read that failed (permission, connection, query error, catalog read).
 *    It wins over everything else, with or without --check.
 *  - 2 (PENDING): only with --check, nothing of exit 1, at least one file
 *    pending.
 *  - 0 (OK): everything else, including plain --status with pending files
 *    (informational mode, unchanged).
 */
final class MigrationStatusExit
{
    public const OK = 0;

    public const ATTENTION = 1;

    public const PENDING = 2;

    /**
     * @param int $attention Modules that reported drift, an unreadable config or a failed read
     * @param int $pending Files pending across all modules that were read
     * @param bool $check Whether --check was given
     */
    public static function code(int $attention, int $pending, bool $check): int
    {
        if ($attention > 0) {
            return self::ATTENTION;
        }

        if ($check && $pending > 0) {
            return self::PENDING;
        }

        return self::OK;
    }
}
