<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Driver-aware runner locking for MigrationManager.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Database;

use Closure;
use PDO;
use Razy\Database;
use Razy\Database\Driver\SQLite;
use Razy\Exception\DatabaseException;
use Throwable;

/**
 * Acquires and releases a deterministic, driver-aware mutual exclusion lock
 * around schema-mutating migration operations.
 *
 * Lock keys are derived from the qualified tracking table name and the
 * manager's ownership scope, so distinct scopes or table prefixes do not
 * block one another while concurrent runners targeting the same scope
 * serialize cleanly.
 */
final class MigrationLock
{
    /** @var int Bounded polling sleep interval in microseconds (50 ms) */
    private const POLL_INTERVAL_US = 50_000;

    /** @var array<string, true> Active in-process locks for in-memory SQLite connections */
    private static array $memoryLocks = [];

    /**
     * Execute $fn while holding the driver-appropriate runner lock.
     *
     * Always releases the lock in `finally`. If $fn throws and lock release
     * also encounters an error, $fn's exception is never masked.
     *
     * @template T
     *
     * @param Database $database Connected database instance
     * @param string $tableName Fully qualified tracking table name (with prefix)
     * @param string $scope Ownership scope of the MigrationManager
     * @param int $timeoutSeconds Non-negative wait budget in seconds
     * @param callable(): T $fn Critical section to run while holding the lock
     *
     * @return T
     *
     * @throws DatabaseException If the lock cannot be acquired
     * @throws Throwable Any exception thrown by $fn
     */
    public static function run(
        Database $database,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
        callable $fn,
    ): mixed {
        $release = self::acquire($database, $tableName, $scope, $timeoutSeconds);

        try {
            return $fn();
        } finally {
            try {
                $release();
            } catch (Throwable) {
                // Never mask an exception thrown by $fn; if $fn succeeded and
                // unlock fails (e.g., dropped session), server-side locks have
                // already been released with the session.
            }
        }
    }

    /**
     * Derive the deterministic signed 32-bit integer key pair for PostgreSQL
     * two-argument advisory locks (`pg_try_advisory_lock(int4, int4)`).
     *
     * @return array{0: int, 1: int}
     */
    public static function postgresKeyPair(string $tableName, string $scope): array
    {
        $bytes = \hash('sha256', "razy:migration-lock:{$tableName}:{$scope}", true);
        $parts = \unpack('N2', $bytes);

        if ($parts === false) {
            throw new DatabaseException("Could not derive PostgreSQL migration lock key for scope '{$scope}'.");
        }

        return [
            self::toSignedInt32((int) $parts[1]),
            self::toSignedInt32((int) $parts[2]),
        ];
    }

    /**
     * Derive the deterministic <= 64-character ASCII key for MySQL/MariaDB
     * named locks (`GET_LOCK(str, timeout)`).
     */
    public static function mysqlKey(string $tableName, string $scope): string
    {
        return 'razy_mig_' . \substr(\hash('sha256', "{$tableName}:{$scope}"), 0, 48);
    }

    /**
     * Derive the deterministic sibling lock file path for a file-backed SQLite
     * database, scoped by table name and scope so distinct scopes do not block
     * each other.
     */
    public static function sqliteLockPath(string $dbPath, string $tableName, string $scope): string
    {
        $hash = \substr(\hash('sha256', "{$tableName}:{$scope}"), 0, 16);

        return "{$dbPath}.{$hash}.razy-migrate.lock";
    }

    /**
     * Acquire the lock for the database's active driver and return its release closure.
     *
     * @return Closure(): void
     */
    private static function acquire(
        Database $database,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): Closure {
        $pdo = $database->getDBAdapter();
        if (!$pdo instanceof PDO) {
            throw new DatabaseException("Cannot acquire migration lock for scope '{$scope}': database is not connected.");
        }

        $driverType = \strtolower($database->getDriverType() ?? 'sqlite');

        return match ($driverType) {
            'pgsql', 'postgres', 'postgresql' => self::acquirePostgres($pdo, $tableName, $scope, $timeoutSeconds),
            'mysql', 'mariadb' => self::acquireMysql($pdo, $tableName, $scope, $timeoutSeconds),
            default => self::acquireSqlite($database, $pdo, $tableName, $scope, $timeoutSeconds),
        };
    }

    /**
     * PostgreSQL session advisory lock via non-blocking polling loop.
     * Never mutates session-level `lock_timeout`.
     *
     * @return Closure(): void
     */
    private static function acquirePostgres(
        PDO $pdo,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): Closure {
        [$k1, $k2] = self::postgresKeyPair($tableName, $scope);
        $deadline = \microtime(true) + $timeoutSeconds;

        try {
            $stmt = $pdo->prepare('SELECT pg_try_advisory_lock(?, ?)');
            if ($stmt === false) {
                throw new DatabaseException("Could not prepare PostgreSQL migration lock statement for scope '{$scope}'.");
            }

            while (true) {
                $stmt->bindValue(1, $k1, PDO::PARAM_INT);
                $stmt->bindValue(2, $k2, PDO::PARAM_INT);
                $stmt->execute();
                $acquired = $stmt->fetchColumn();
                $stmt->closeCursor();

                if (\in_array($acquired, [true, 1, '1', 't'], true)) {
                    return static function () use ($pdo, $k1, $k2): void {
                        $unlock = $pdo->prepare('SELECT pg_advisory_unlock(?, ?)');
                        if ($unlock !== false) {
                            $unlock->bindValue(1, $k1, PDO::PARAM_INT);
                            $unlock->bindValue(2, $k2, PDO::PARAM_INT);
                            $unlock->execute();
                            $unlock->closeCursor();
                        }
                    };
                }

                $remaining = $deadline - \microtime(true);
                if ($remaining <= 0) {
                    throw new DatabaseException(
                        "Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s",
                    );
                }

                \usleep(\min(self::POLL_INTERVAL_US, \max(1, (int) ($remaining * 1_000_000))));
            }
        } catch (DatabaseException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DatabaseException(
                "Failed to acquire PostgreSQL migration lock for scope '{$scope}': {$e->getMessage()}",
                0,
                $e,
            );
        }
    }

    /**
     * MySQL / MariaDB named advisory lock via GET_LOCK / RELEASE_LOCK.
     *
     * @return Closure(): void
     */
    private static function acquireMysql(
        PDO $pdo,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): Closure {
        $key = self::mysqlKey($tableName, $scope);

        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            if ($stmt === false) {
                throw new DatabaseException("Could not prepare MySQL migration lock statement for scope '{$scope}'.");
            }

            $stmt->bindValue(1, $key, PDO::PARAM_STR);
            $stmt->bindValue(2, $timeoutSeconds, PDO::PARAM_INT);
            $stmt->execute();
            $val = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (DatabaseException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DatabaseException(
                "Failed to acquire MySQL migration lock for scope '{$scope}': {$e->getMessage()}",
                0,
                $e,
            );
        }

        if ($val === false || $val === null || !\is_numeric($val) || (int) $val !== 1) {
            throw new DatabaseException(
                "Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s",
            );
        }

        return static function () use ($pdo, $key): void {
            $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            if ($unlock !== false) {
                $unlock->bindValue(1, $key, PDO::PARAM_STR);
                $unlock->execute();
                $unlock->closeCursor();
            }
        };
    }

    /**
     * SQLite lock: sibling file `flock()` when file-backed, or in-process
     * static lock map for `:memory:` / `mode=memory` databases.
     *
     * @return Closure(): void
     */
    private static function acquireSqlite(
        Database $database,
        PDO $pdo,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): Closure {
        $dbPath = self::resolveSqliteFilePath($database);
        if ($dbPath !== null) {
            return self::acquireSqliteFile($dbPath, $tableName, $scope, $timeoutSeconds);
        }

        $key = \spl_object_id($pdo) . ':' . $tableName . ':' . $scope;
        if (isset(self::$memoryLocks[$key])) {
            throw new DatabaseException(
                "Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s",
            );
        }

        self::$memoryLocks[$key] = true;

        return static function () use ($key): void {
            unset(self::$memoryLocks[$key]);
        };
    }

    /**
     * Acquire a non-blocking exclusive `flock()` on a sibling lock file with
     * bounded polling until deadline.
     *
     * @return Closure(): void
     */
    private static function acquireSqliteFile(
        string $dbPath,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): Closure {
        $lockPath = self::sqliteLockPath($dbPath, $tableName, $scope);
        $fp = @\fopen($lockPath, 'c+');

        if ($fp === false) {
            throw new DatabaseException(
                "Could not open migration lock file '{$lockPath}' for scope '{$scope}'.",
            );
        }

        $deadline = \microtime(true) + $timeoutSeconds;

        while (true) {
            if (\flock($fp, LOCK_EX | LOCK_NB)) {
                return static function () use ($fp): void {
                    try {
                        @\flock($fp, LOCK_UN);
                    } finally {
                        @\fclose($fp);
                    }
                };
            }

            $remaining = $deadline - \microtime(true);
            if ($remaining <= 0) {
                @\fclose($fp);

                throw new DatabaseException(
                    "Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s",
                );
            }

            \usleep(\min(self::POLL_INTERVAL_US, \max(1, (int) ($remaining * 1_000_000))));
        }
    }

    /**
     * Resolve the filesystem path for a file-backed SQLite database, or null
     * when the connection is in-memory (`:memory:` / `mode=memory`) or has no
     * inspectable SQLite file path.
     */
    private static function resolveSqliteFilePath(Database $database): ?string
    {
        $driver = $database->getDriver();
        if (!$driver instanceof SQLite) {
            return null;
        }

        $raw = \trim($driver->getDatabasePath());
        if ($raw === '' || \strcasecmp($raw, ':memory:') === 0) {
            return null;
        }

        if (\stripos($raw, 'mode=memory') !== false || \stripos($raw, 'file::memory:') === 0) {
            return null;
        }

        $path = $raw;
        if (\stripos($path, 'file:') === 0) {
            $path = \substr($path, 5);
            $qPos = \strpos($path, '?');
            if ($qPos !== false) {
                $path = \substr($path, 0, $qPos);
            }
            $path = \rawurldecode($path);
            if ($path === '' || \strcasecmp($path, ':memory:') === 0) {
                return null;
            }
        }

        $real = \realpath($path);
        if ($real !== false) {
            return $real;
        }

        $dir = \realpath(\dirname($path));

        return $dir !== false ? $dir . DIRECTORY_SEPARATOR . \basename($path) : $path;
    }

    /**
     * Convert an unsigned 32-bit integer (from `unpack('N')`) into a signed
     * 32-bit integer accepted by PostgreSQL `int4` functions.
     */
    private static function toSignedInt32(int $value): int
    {
        if ($value >= 0x80000000) {
            return $value - 0x100000000;
        }

        return $value;
    }
}
