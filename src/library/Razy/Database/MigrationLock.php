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
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function run(
        Database $database,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
        callable $fn,
    ): mixed {
        $acquiredPdo = $database->getDBAdapter();
        [$release, $sessionBound] = self::acquire($database, $tableName, $scope, $timeoutSeconds);

        try {
            $driver = $database->getDriver();
            $result = ($sessionBound && $driver !== null) ? $driver->withoutReconnect($fn) : $fn();

            if ($sessionBound && $database->getDBAdapter() !== $acquiredPdo) {
                throw new DatabaseException("Migration lock session was lost during execution for scope '{$scope}'.");
            }

            return $result;
        } finally {
            try {
                $release();
            } catch (Throwable) {
                // Never mask an exception thrown by $fn; on a dropped session the server already freed the lock.
            }
        }
    }

    /**
     * Deterministic signed int32 key pair for PostgreSQL `pg_try_advisory_lock(int4, int4)`.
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

    /** Deterministic <= 64-character ASCII key for MySQL/MariaDB `GET_LOCK(str, timeout)`. */
    public static function mysqlKey(string $tableName, string $scope): string
    {
        return 'razy_mig_' . \substr(\hash('sha256', "{$tableName}:{$scope}"), 0, 48);
    }

    /** Deterministic sibling lock file path for a file-backed SQLite database. */
    public static function sqliteLockPath(string $dbPath, string $tableName, string $scope): string
    {
        $hash = \substr(\hash('sha256', "{$tableName}:{$scope}"), 0, 16);

        return "{$dbPath}.{$hash}.razy-migrate.lock";
    }

    /**
     * Resolve the canonical filesystem path for a file-backed SQLite database, or null for in-memory.
     */
    public static function resolveSqliteFilePath(Database $database): ?string
    {
        $driver = $database->getDriver();
        if (!$driver instanceof SQLite) {
            return null;
        }

        // Ask SQLite itself first so URI query rules can never disagree with the opened file.
        $pdo = $database->getDBAdapter();
        if ($pdo instanceof PDO) {
            $pragmaPath = self::sqliteMainFileFromPragma($pdo);
            if ($pragmaPath !== false) {
                return $pragmaPath === '' ? null : self::canonicalizePath($pragmaPath);
            }
        }

        $raw = \trim($driver->getDatabasePath());
        if ($raw === '' || \strcasecmp($raw, ':memory:') === 0) {
            return null;
        }

        $path = \strncasecmp($raw, 'file:', 5) === 0 ? self::parseSqliteUriPath(\substr($raw, 5)) : $raw;

        return $path === null ? null : self::canonicalizePath($path);
    }

    /**
     * @return array{0: Closure(): void, 1: bool}
     */
    private static function acquire(
        Database $database,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): array {
        $pdo = $database->getDBAdapter();
        if (!$pdo instanceof PDO) {
            throw new DatabaseException("Cannot acquire migration lock for scope '{$scope}': database is not connected.");
        }

        $driverType = \strtolower($database->getDriverType() ?? 'sqlite');

        return match ($driverType) {
            'pgsql', 'postgres', 'postgresql' => [self::acquirePostgres($pdo, $tableName, $scope, $timeoutSeconds), true],
            'mysql', 'mariadb' => [self::acquireMysql($pdo, $tableName, $scope, $timeoutSeconds), true],
            default => [self::acquireSqlite($database, $pdo, $tableName, $scope, $timeoutSeconds), false],
        };
    }

    /** @return Closure(): void */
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
                    throw new DatabaseException("Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s");
                }

                \usleep(\min(self::POLL_INTERVAL_US, \max(1, (int) ($remaining * 1_000_000))));
            }
        } catch (DatabaseException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DatabaseException("Failed to acquire PostgreSQL migration lock for scope '{$scope}': {$e->getMessage()}", 0, $e);
        }
    }

    /** @return Closure(): void */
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
            throw new DatabaseException("Failed to acquire MySQL migration lock for scope '{$scope}': {$e->getMessage()}", 0, $e);
        }

        if ($val === null) {
            throw new DatabaseException("MySQL server error while acquiring migration lock for scope '{$scope}'.");
        }

        if ($val === false || !\is_numeric($val) || (int) $val !== 1) {
            throw new DatabaseException("Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s");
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

    /** @return Closure(): void */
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
            throw new DatabaseException("Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s");
        }

        self::$memoryLocks[$key] = true;

        return static function () use ($key): void {
            unset(self::$memoryLocks[$key]);
        };
    }

    /** @return Closure(): void */
    private static function acquireSqliteFile(
        string $dbPath,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
    ): Closure {
        $lockPath = self::sqliteLockPath($dbPath, $tableName, $scope);
        $fp = @\fopen($lockPath, 'c+');

        if ($fp === false) {
            throw new DatabaseException("Could not open migration lock file '{$lockPath}' for scope '{$scope}'.");
        }
        @\chmod($lockPath, 0o600);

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

                throw new DatabaseException("Could not acquire migration lock for scope '{$scope}' within {$timeoutSeconds}s");
            }

            \usleep(\min(self::POLL_INTERVAL_US, \max(1, (int) ($remaining * 1_000_000))));
        }
    }

    /** Read 'main' DB file from SQLite PRAGMA database_list ('' = memory, false = unavailable). */
    private static function sqliteMainFileFromPragma(PDO $pdo): string|false
    {
        try {
            $stmt = $pdo->query('PRAGMA database_list');
            if ($stmt === false) {
                return false;
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            foreach ($rows as $row) {
                if (($row['name'] ?? null) === 'main' && \is_string($row['file'] ?? null)) {
                    return $row['file'];
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private static function canonicalizePath(string $path): string
    {
        $real = \realpath($path);
        if ($real !== false) {
            return $real;
        }
        $dir = \realpath(\dirname($path));

        return $dir !== false ? $dir . DIRECTORY_SEPARATOR . \basename($path) : $path;
    }

    private static function parseSqliteUriPath(string $uriBody): ?string
    {
        $hashPos = \strpos($uriBody, '#');
        if ($hashPos !== false) {
            $uriBody = \substr($uriBody, 0, $hashPos);
        }

        $qPos = \strpos($uriBody, '?');
        if ($qPos !== false) {
            $query = \substr($uriBody, $qPos + 1);
            $uriBody = \substr($uriBody, 0, $qPos);
            $lastMode = null;
            foreach (\explode('&', $query) as $param) {
                $kv = \explode('=', $param, 2);
                if (\count($kv) === 2 && \rawurldecode($kv[0]) === 'mode') {
                    $lastMode = \rawurldecode($kv[1]);
                }
            }
            if ($lastMode === 'memory') {
                return null;
            }
        }

        if (\str_starts_with($uriBody, '///')) {
            $uriBody = \substr($uriBody, 2);
        } elseif (\str_starts_with($uriBody, '//')) {
            $slashPos = \strpos($uriBody, '/', 2);
            if ($slashPos !== false) {
                $authority = \strtolower(\substr($uriBody, 2, $slashPos - 2));
                if ($authority === '' || $authority === 'localhost' || $authority === '127.0.0.1') {
                    $uriBody = \substr($uriBody, $slashPos);
                }
            }
        }

        $path = \rawurldecode($uriBody);

        return ($path === '' || \strcasecmp($path, ':memory:') === 0) ? null : $path;
    }

    private static function toSignedInt32(int $value): int
    {
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }
}
