<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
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

/** @internal SQLite lock identity, using a file lock or an in-process reservation. */
final class SqliteMigrationLock
{
    /** @var array<string, true> Active in-process locks for in-memory databases */
    private static array $memoryLocks = [];

    public static function lockPath(string $dbPath, string $tableName, string $scope): string
    {
        $hash = \substr(\hash('sha256', $dbPath . "\0" . \strtolower($tableName) . "\0" . $scope), 0, 32);

        return \dirname($dbPath) . DIRECTORY_SEPARATOR . ".razy-migrate-{$hash}.lock";
    }

    public static function resolveFilePath(Database $database): ?string
    {
        $driver = $database->getDriver();
        if (!$driver instanceof SQLite && \strtolower($database->getDriverType() ?? '') !== 'sqlite') {
            throw new DatabaseException('Cannot resolve SQLite migration lock for an unsupported database driver.');
        }

        // Ask SQLite first so URI query rules agree with the file actually opened.
        $pdo = $database->getDBAdapter();
        if ($pdo !== null) {
            $pragmaPath = self::mainFileFromPragma($pdo);
            if ($pragmaPath !== false) {
                return $pragmaPath === '' ? null : self::canonicalizePath($pragmaPath);
            }
        }

        if (!$driver instanceof SQLite) {
            throw new DatabaseException('Cannot determine the SQLite database path for the migration lock.');
        }

        $path = self::configuredPath($driver);

        return $path === null ? null : self::canonicalizePath($path);
    }

    /** @return Closure(): void */
    public static function acquire(Database $database, PDO $pdo, string $tableName, string $scope, int $timeoutSeconds): Closure
    {
        $dbPath = self::resolveFilePath($database);
        if ($dbPath !== null) {
            return self::acquireFile(self::lockPath($dbPath, $tableName, $scope), $scope, $timeoutSeconds);
        }

        $identity = self::memoryIdentity($database, $pdo);
        $key = $identity . "\0" . \strtolower($tableName) . "\0" . $scope;
        if (isset(self::$memoryLocks[$key])) {
            throw MigrationLock::timeout($scope, $timeoutSeconds);
        }

        self::$memoryLocks[$key] = true;

        return static function () use ($key): void {
            unset(self::$memoryLocks[$key]);
        };
    }

    /** @return Closure(): void */
    private static function acquireFile(string $lockPath, string $scope, int $timeoutSeconds): Closure
    {
        $fp = @\fopen($lockPath, 'c+');
        if ($fp === false) {
            throw new DatabaseException("Could not open migration lock file '{$lockPath}' for scope '{$scope}'.");
        }
        @\chmod($lockPath, 0o600);

        try {
            MigrationLock::poll(static fn (): bool => \flock($fp, LOCK_EX | LOCK_NB), $scope, $timeoutSeconds);
        } catch (Throwable $e) {
            @\fclose($fp);

            throw $e;
        }

        return static function () use ($fp, $scope): void {
            if (!@\fclose($fp)) {
                throw new DatabaseException("Could not release SQLite migration lock for scope '{$scope}'.");
            }
        };
    }

    /** Read the main file from SQLite ('' = memory, false = unavailable). */
    private static function mainFileFromPragma(PDO $pdo): string|false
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

    private static function memoryIdentity(Database $database, PDO $pdo): string
    {
        $driver = $database->getDriver();
        if ($driver instanceof SQLite && \str_starts_with($driver->getDatabasePath(), 'file:')) {
            [$uriName, $options] = self::parseUri($driver->getDatabasePath());
            if (($options['cache'] ?? '') === 'shared') {
                return 'shared-mem:' . $uriName;
            }
        }

        return (string) \spl_object_id($pdo);
    }

    private static function configuredPath(SQLite $driver): ?string
    {
        $path = \trim($driver->getDatabasePath());
        if (\strncasecmp($path, 'file:', 5) === 0) {
            [$path, $options] = self::parseUri($path);
            if (($options['mode'] ?? '') === 'memory') {
                return null;
            }
            if (DIRECTORY_SEPARATOR === '\\' && \preg_match('~^/[A-Za-z]:/~', $path)) {
                $path = \substr($path, 1);
            }
        }

        return ($path === '' || \strcasecmp($path, ':memory:') === 0) ? null : $path;
    }

    /** @return array{string, array<string, string>} URI filename and decoded options (last value wins). */
    private static function parseUri(string $uri): array
    {
        $body = \explode('#', \substr($uri, 5), 2)[0];
        [$path, $query] = \array_pad(\explode('?', $body, 2), 2, '');
        $options = [];
        foreach (\explode('&', $query) as $param) {
            $pair = \explode('=', $param, 2);
            if (\count($pair) === 2) {
                $options[\rawurldecode($pair[0])] = \rawurldecode($pair[1]);
            }
        }

        $path = \preg_replace('~^//(?:localhost|127\.0\.0\.1)?(?=/)~i', '', $path) ?? $path;

        return [\rawurldecode($path), $options];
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
}
