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
use PDOException;
use PDOStatement;
use Razy\Database;
use Razy\Error\ErrorReporter;
use Razy\Exception\DatabaseException;
use Throwable;

/**
 * Acquires and releases a deterministic, driver-aware mutual exclusion lock
 * around schema-mutating migration operations.
 */
final class MigrationLock
{
    private const POLL_INTERVAL_US = 50_000;

    private const POSTGRES_SUCCESS = [true, 1, '1', 't'];

    private const MYSQL_SUCCESS = [1, '1'];

    /** @var array<string, true> Active server locks by PDO session and migration target */
    private static array $activeRuns = [];

    /**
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
        $pdo = self::requireAvailableAdapter($database, $scope);
        $driverType = \strtolower($database->getDriverType() ?? '');

        return match ($driverType) {
            'pgsql', 'postgres', 'postgresql' => self::runServer($database, $pdo, 'pgsql', $tableName, $scope, $timeoutSeconds, $fn),
            'mysql', 'mariadb' => self::runServer($database, $pdo, 'mysql', $tableName, $scope, $timeoutSeconds, $fn),
            default => self::runLocked($pdo, $database->getTransaction(), SqliteMigrationLock::acquire($database, $pdo, $tableName, $scope, $timeoutSeconds), $fn, $scope),
        };
    }

    /** @return array{0: int, 1: int} Signed int32 keys for PostgreSQL advisory locks. */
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

    /** Deterministic <= 64-character ASCII key for MySQL/MariaDB. */
    public static function mysqlKey(string $tableName, string $scope, string $databaseName = ''): string
    {
        $target = $databaseName === '' ? "{$tableName}:{$scope}" : \strtolower($databaseName) . "\0{$tableName}\0{$scope}";

        return 'razy_mig_' . \substr(\hash('sha256', $target), 0, 48);
    }

    /** Deterministic sibling lock file path for a file-backed SQLite database. */
    public static function sqliteLockPath(string $dbPath, string $tableName, string $scope): string
    {
        return SqliteMigrationLock::lockPath($dbPath, $tableName, $scope);
    }

    /** Resolve the canonical SQLite filesystem path, or null for an in-memory database. */
    public static function resolveSqliteFilePath(Database $database): ?string
    {
        return SqliteMigrationLock::resolveFilePath($database);
    }

    /**
     * Always try immediately. Never retry after the monotonic deadline.
     *
     * @internal
     *
     * @param callable(): bool $attempt
     */
    public static function poll(callable $attempt, string $scope, int $timeoutSeconds): void
    {
        $deadline = \hrtime(true) + $timeoutSeconds * 1_000_000_000;
        do {
            if ($attempt()) {
                return;
            }

            $remaining = $deadline - \hrtime(true);
            if ($remaining <= 0) {
                break;
            }

            \usleep((int) \min(self::POLL_INTERVAL_US, \ceil($remaining / 1_000)));
        } while (\hrtime(true) < $deadline);

        throw self::timeout($scope, $timeoutSeconds);
    }

    /** @internal */
    public static function timeout(string $scope, int $seconds): DatabaseException
    {
        return new DatabaseException("Could not acquire migration lock for scope '{$scope}' within {$seconds}s");
    }

    private static function requireAvailableAdapter(Database $database, string $scope): PDO
    {
        $pdo = $database->getDBAdapter();
        if ($pdo === null) {
            throw new DatabaseException("Cannot acquire migration lock for scope '{$scope}': database is not connected.");
        }
        if ($database->inTransaction() || $pdo->inTransaction()) {
            throw new DatabaseException("Cannot acquire migration lock for scope '{$scope}' while a database transaction is active.");
        }

        return $pdo;
    }

    /**
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private static function runServer(
        Database $database,
        PDO $pdo,
        string $driverType,
        string $tableName,
        string $scope,
        int $timeoutSeconds,
        callable $fn,
        bool $canRecover = true,
    ): mixed {
        $runKey = \spl_object_id($pdo) . ':' . $driverType . ':' . \strtolower($tableName) . "\0" . $scope;
        if (isset(self::$activeRuns[$runKey])) {
            throw new DatabaseException("Cannot reenter migration lock for scope '{$scope}' on the same database session.");
        }

        self::$activeRuns[$runKey] = true;
        $driver = $database->getDriver();

        try {
            $transaction = $database->getTransaction();
            try {
                $release = self::acquireServer($pdo, $driverType, $tableName, $scope, $timeoutSeconds);
            } catch (DatabaseException $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($canRecover && $e instanceof PDOException && $database->recoverAfterConnectionLoss($e)) {
                    unset(self::$activeRuns[$runKey]);

                    return self::runServer($database, self::requireAvailableAdapter($database, $scope), $driverType, $tableName, $scope, $timeoutSeconds, $fn, false);
                }

                throw new DatabaseException("Failed to acquire {$driverType} migration lock for scope '{$scope}'.", 0, $e);
            }

            return self::runLocked($pdo, $transaction, $release, static function () use ($database, $pdo, $driver, $scope, $fn): mixed {
                $result = $driver !== null ? $driver->withoutReconnect($fn) : $fn();
                if ($database->getDBAdapter() !== $pdo) {
                    throw new DatabaseException("Migration lock session was lost during execution for scope '{$scope}'.");
                }

                return $result;
            }, $scope);
        } finally {
            unset(self::$activeRuns[$runKey]);
        }
    }

    /**
     * @template T
     *
     * @param Closure(): void $release
     * @param callable(): T $fn
     *
     * @return T
     */
    private static function runLocked(PDO $pdo, ?Transaction $transaction, Closure $release, callable $fn, string $scope): mixed
    {
        try {
            $result = $fn();
        } finally {
            $rollbackFailure = null;
            $releaseFailure = null;
            $rolledBack = false;
            $rollbackMessage = "Could not roll back the open migration transaction for scope '{$scope}'.";
            $releaseMessage = "Could not release migration lock for scope '{$scope}'.";
            try {
                // PostgreSQL cannot run the advisory unlock SQL in an aborted transaction.
                if ($pdo->inTransaction()) {
                    if (!$pdo->rollBack()) {
                        throw new DatabaseException($rollbackMessage);
                    }
                    $transaction?->resetAfterPdoRollback($pdo);
                    $rolledBack = true;
                }
            } catch (Throwable $e) {
                $rollbackFailure = $e instanceof DatabaseException
                    ? $e
                    : new DatabaseException($rollbackMessage, 0, $e);
            }

            try {
                $release();
            } catch (Throwable $e) {
                $releaseFailure = $e instanceof DatabaseException
                    ? $e
                    : new DatabaseException($releaseMessage, 0, $e);
            }

            if ($rollbackFailure !== null) {
                self::reportCleanupFailure($rollbackMessage);
            }
            if ($releaseFailure !== null) {
                self::reportCleanupFailure($releaseMessage);
            }
        }

        if ($rollbackFailure !== null && $releaseFailure !== null) {
            throw new DatabaseException("Rollback and unlock both failed for scope '{$scope}'.", 0, $rollbackFailure);
        }
        $cleanupFailure = $rollbackFailure ?? $releaseFailure;
        if ($cleanupFailure !== null) {
            throw $cleanupFailure;
        }
        if ($rolledBack) {
            throw new DatabaseException("Migration execution for scope '{$scope}' left a database transaction open. The transaction was rolled back.");
        }

        return $result;
    }

    private static function reportCleanupFailure(string $message): void
    {
        try {
            // Driver exception messages can contain connection details.
            ErrorReporter::warn($message);
        } catch (Throwable) {
            // A diagnostic must never replace the migration or cleanup failure.
        }
    }

    /** @return Closure(): void */
    private static function acquireServer(PDO $pdo, string $driverType, string $tableName, string $scope, int $timeoutSeconds): Closure
    {
        if ($driverType === 'pgsql') {
            $key = self::postgresKeyPair($tableName, $scope);
            $success = self::POSTGRES_SUCCESS;
            $unlockSql = 'SELECT pg_advisory_unlock(CAST(? AS integer), CAST(? AS integer))';
            $stmt = self::prepareLockStatement($pdo, 'SELECT pg_try_advisory_lock(CAST(? AS integer), CAST(? AS integer))', $key, $scope);
            $firstAttempt = true;
            self::poll(static function () use ($stmt, $scope, &$firstAttempt): bool {
                try {
                    return \in_array(self::executeLockStatement($stmt, $scope), self::POSTGRES_SUCCESS, true);
                } catch (PDOException $e) {
                    if ($firstAttempt) {
                        throw $e;
                    }

                    throw new DatabaseException("Failed while polling for PostgreSQL migration lock for scope '{$scope}'.", 0, $e);
                } finally {
                    $firstAttempt = false;
                }
            }, $scope, $timeoutSeconds);
        } else {
            $key = [self::mysqlKey($tableName, $scope, self::mysqlDatabaseName($pdo))];
            $success = self::MYSQL_SUCCESS;
            $unlockSql = 'SELECT RELEASE_LOCK(?)';
            $stmt = self::prepareLockStatement($pdo, 'SELECT GET_LOCK(?, ?)', [...$key, $timeoutSeconds], $scope);
            $acquired = self::executeLockStatement($stmt, $scope);
            if ($acquired === null) {
                throw new DatabaseException("MySQL server error while acquiring migration lock for scope '{$scope}'.");
            }
            if (!\in_array($acquired, $success, true)) {
                throw self::timeout($scope, $timeoutSeconds);
            }
        }

        return static function () use ($pdo, $scope, $key, $success, $unlockSql): void {
            $stmt = self::prepareLockStatement($pdo, $unlockSql, $key, $scope);
            if (!\in_array(self::executeLockStatement($stmt, $scope), $success, true)) {
                throw new DatabaseException("Could not release migration lock for scope '{$scope}'.");
            }
        };
    }

    private static function mysqlDatabaseName(PDO $pdo): string
    {
        $stmt = $pdo->query('SELECT DATABASE()');
        if ($stmt === false) {
            return '';
        }
        try {
            $name = $stmt->fetchColumn();

            return \is_string($name) ? $name : '';
        } finally {
            $stmt->closeCursor();
        }
    }

    /** @param list<int|string> $params */
    private static function prepareLockStatement(PDO $pdo, string $sql, array $params, string $scope): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            throw new DatabaseException("Could not prepare migration lock statement for scope '{$scope}'.");
        }
        foreach ($params as $index => $value) {
            if (!$stmt->bindValue($index + 1, $value, \is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR)) {
                throw new DatabaseException("Could not bind migration lock statement for scope '{$scope}'.");
            }
        }

        return $stmt;
    }

    private static function executeLockStatement(PDOStatement $stmt, string $scope): mixed
    {
        if (!$stmt->execute()) {
            throw new DatabaseException("Could not execute migration lock statement for scope '{$scope}'.");
        }
        try {
            return $stmt->fetchColumn();
        } finally {
            $stmt->closeCursor();
        }
    }

    private static function toSignedInt32(int $value): int
    {
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }
}
