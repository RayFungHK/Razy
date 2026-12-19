<?php

/**
 * One isolated PostgreSQL database per test, plus throw-away login roles.
 *
 * Every test creates a database named rzg1_<16 hex> and roles named
 * rzg1r_<16 hex> (synthetic, random password), works only there, and drops
 * exactly those names at the end. Skipped without RAZY_TEST_PGSQL_HOST,
 * without CREATEDB/CREATEROLE, or before PostgreSQL 13. Messages never carry
 * host, port, user, password or DSN.
 *
 * The using class calls openIsolated() in setUp() and closeIsolated() in
 * tearDown(), so the trait composes with traits that own setUp().
 *
 * This file is part of Razy.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PDOException;
use Razy\Database;
use RuntimeException;

trait PostgresIsolationTrait
{
    private ?Database $admin = null;

    private ?string $isolated = null;

    /** @var array<string, string> role => password */
    private array $roles = [];

    private Database $owner;

    private function openIsolated(): void
    {
        $this->createIsolatedDatabase();
        $this->owner = $this->connect((string) $this->isolated);
        $this->assertTrue($this->isolated === $this->owner->getDBAdapter()->query('SELECT current_database()')->fetchColumn(), 'refusing to run: not the isolated database');
    }

    /** Drop the generated database, then the generated roles; only names matching the generated patterns. */
    private function closeIsolated(): void
    {
        unset($this->owner);
        [$name, $admin, $roles] = [$this->isolated, $this->admin, $this->roles];
        [$this->isolated, $this->admin, $this->roles] = [null, null, []];
        if ($admin === null) {
            return;
        }
        $pdo = $admin->getDBAdapter();
        if ($name !== null && \preg_match('/^rzg1_[0-9a-f]{16}$/D', $name) === 1) {
            $this->retry(fn () => $pdo->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)'), "database {$name}");
        }
        foreach (\array_keys($roles) as $role) {
            if (\preg_match('/^rzg1r_[0-9a-f]{16}$/D', $role) === 1) {
                $this->retry(fn () => $pdo->exec("DROP ROLE IF EXISTS {$role}"), "role {$role}");
            }
        }
    }

    private function pdo(): PDO
    {
        return $this->owner->getDBAdapter();
    }

    /** A LOGIN role with a random password and no privilege beyond CONNECT on the isolated database. */
    private function createRole(): string
    {
        $role = 'rzg1r_' . \bin2hex(\random_bytes(8));
        $password = \bin2hex(\random_bytes(16));
        try {
            $this->admin?->getDBAdapter()->exec("CREATE ROLE {$role} LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD '{$password}'");
        } catch (PDOException) {
            $this->markTestSkipped('the test role cannot create roles (CREATEROLE is required)');
        }
        $this->roles[$role] = $password;

        return $role;
    }

    private function asRole(string $role): Database
    {
        return $this->connect((string) $this->isolated, $role, $this->roles[$role]);
    }

    /**
     * Connection settings for a module config (`database.connection`), for the owner or a generated role.
     *
     * @return array{host: string, port: int, database: string, username: string, password: string}
     */
    private function connection(?string $role = null): array
    {
        $s = $this->settings();

        return ['host' => $s['host'], 'port' => $s['port'], 'database' => (string) $this->isolated,
            'username' => $role ?? $s['username'], 'password' => $role === null ? $s['password'] : $this->roles[$role]];
    }

    /** Every relation in the public schema (catalog row version and file node) and every row of the given tables. */
    private function catalogFingerprint(string ...$tables): string
    {
        $parts = [\json_encode($this->pdo()->query('SELECT c.relname, c.relkind, CAST(c.xmin AS text) AS x, c.relfilenode FROM pg_catalog.pg_class c '
            . "JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC))];
        foreach ($tables as $table) {
            $parts[] = \json_encode($this->pdo()->query("SELECT string_agg(attname || ':' || format_type(atttypid, atttypmod), ',' ORDER BY attnum) "
                . "FROM pg_attribute WHERE attrelid = '{$table}'::regclass AND attnum > 0 AND NOT attisdropped")->fetchColumn());
            $parts[] = \json_encode($this->pdo()->query("SELECT CAST(xmin AS text) AS x, CAST(ctid AS text) AS c, * FROM {$table} ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC));
        }

        return \implode("\n", $parts);
    }

    /** @return list<string> */
    private function userTables(): array
    {
        return $this->pdo()->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> statements Razy sent on this connection that are not reads */
    private function writes(Database $db): array
    {
        return \array_values(\array_filter($db->getQueried(), static fn (string $sql): bool => \preg_match('/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|GRANT|REVOKE)\b/i', $sql) === 1));
    }

    /**
     * @return array{host: string, port: int, admin: string, username: string, password: string}
     */
    private function settings(): array
    {
        $host = \getenv('RAZY_TEST_PGSQL_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('RAZY_TEST_PGSQL_HOST not set');
        }
        $port = \getenv('RAZY_TEST_PGSQL_PORT') ?: '5432';
        $admin = \getenv('RAZY_TEST_PGSQL_DB') ?: 'razy_test';
        $user = \getenv('RAZY_TEST_PGSQL_USER') ?: 'razy';
        $valid = \preg_match('#^[A-Za-z0-9._:/-]{1,200}$#D', $host) === 1 && \preg_match('/^[0-9]{1,5}$/D', $port) === 1
            && \preg_match('/^[A-Za-z0-9_.-]{1,63}$/D', $admin) === 1 && \preg_match('/^[A-Za-z0-9_.-]{1,63}$/D', $user) === 1;
        if (!$valid) {
            $this->fail('a RAZY_TEST_PGSQL_* value has an unsupported format (values are never printed)');
        }

        return ['host' => $host, 'port' => (int) $port, 'admin' => $admin, 'username' => $user, 'password' => \getenv('RAZY_TEST_PGSQL_PASSWORD') ?: 'razy'];
    }

    private function connect(string $database, ?string $user = null, ?string $password = null): Database
    {
        $s = $this->settings();
        $db = new Database('rz_status_pg_' . \bin2hex(\random_bytes(4)));
        $ok = $db->connectWithDriver('pgsql', ['host' => $s['host'], 'port' => $s['port'], 'database' => $database,
            'username' => $user ?? $s['username'], 'password' => $password ?? $s['password']]);
        if (!$ok) {
            $this->fail('could not connect to the test PostgreSQL (connection details are never printed)');
        }

        return $db;
    }

    private function createIsolatedDatabase(): void
    {
        $admin = $this->connect($this->settings()['admin']);
        $pdo = $admin->getDBAdapter();
        if ((int) $pdo->query('SHOW server_version_num')->fetchColumn() < 130000) {
            $this->markTestSkipped('PostgreSQL 13 or later is required (DROP DATABASE ... WITH (FORCE))');
        }
        $name = 'rzg1_' . \bin2hex(\random_bytes(8));
        $stmt = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $stmt->execute([$name]);
        if ($stmt->fetchColumn() !== false) {
            $this->fail('refusing to run: the generated database name already exists (nothing was dropped)');
        }
        try {
            $pdo->exec('CREATE DATABASE "' . $name . '"');
        } catch (PDOException) {
            $this->markTestSkipped('the test role cannot create a database (CREATEDB is required)');
        }
        $this->admin = $admin;
        $this->isolated = $name;
    }

    private function retry(callable $drop, string $what): void
    {
        for ($try = 0; $try < 40; ++$try) {
            try {
                $drop();

                return;
            } catch (PDOException) {
                \usleep(100_000);
            }
        }

        throw new RuntimeException("could not drop the isolated test {$what}; drop it by hand");
    }
}
