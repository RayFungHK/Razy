<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\MigrationLedgerReader;
use Razy\Database\MigrationLock;
use Razy\Database\MigrationManager;
use Razy\Database\PostgresSearchPath;

/**
 * RZ-G1 status (PR 1) on real PostgreSQL, by search_path: the ledger lives in
 * a schema with an ordinary, upper-case, comma or double-quote name. In each
 * case the owner and a read-only role read it, a role without USAGE on the
 * schema gets a read failure (never "absent"), and a ledger that really does
 * not exist reads as absent. Every status run is read-only: no write, no
 * ALTER, no runner lock (it completes while another session holds that
 * lock), and the schema's catalog and rows are unchanged. Also: `$user`, a
 * ledger that resolves winning over a hidden same-named one, and the
 * shared-search_path cost written in the CHANGELOG. Isolation:
 * PostgresIsolationTrait.
 */
#[CoversClass(MigrationLedgerReader::class)]
#[CoversClass(PostgresSearchPath::class)]
#[CoversClass(MigrationManager::class)]
#[Group('migration-status')]
class MigrationStatusSearchPathPostgresTest extends TestCase
{
    use MigrationLedgerPostgresTrait;

    /**
     * @return array<string, array{string}>
     */
    public static function schemaNames(): array
    {
        return ['ordinary' => ['rz_app'], 'upper case' => ['RzApp'], 'comma' => ['rz,app'], 'double quote' => ['rz"app']];
    }

    /**
     * Values stored verbatim (set_config(), PGOPTIONS, postgresql.conf): the server lower-cases an unquoted entry
     * before it compares it with $user, so `$USER` is the role's own schema; a quoted `"$USER"` is a literal name.
     *
     * @return array<string, array{string, bool}>
     */
    public static function userEntries(): array
    {
        return ['quoted $user' => ['"$user", public', true], 'unquoted $user' => ['$user,public', true],
            'unquoted $USER' => ['$USER,public', true], 'unquoted $User' => ['$User, public', true], 'quoted "$USER" is literal' => ['"$USER", public', false]];
    }

    /**
     * Characters the server reads differently from PHP's defaults: a vertical tab is part of a name (not whitespace on
     * PostgreSQL 16), and only A-Z is lower-cased (`ÉCOLE` is the schema `École`). A ledger there without USAGE fails.
     *
     * @return array<string, array{string, string}>
     */
    public static function serverSpellings(): array
    {
        return ['vertical tab' => ["\vten", "\vten"], 'non-ASCII upper case' => ['ÉCOLE', 'École']];
    }

    /**
     * An empty path (`''`, or `""` as `SET search_path TO ''` stores it) searches no schema on the server, so even a
     * readable ledger in public is absent there; status reads absent, as the server resolves it.
     *
     * @return array<string, array{string}>
     */
    public static function emptyPaths(): array
    {
        return ['empty string' => [''], 'empty quoted name' => ['""'], 'two empty quoted names' => ['"", ""']];
    }

    private static function ident(string $name): string
    {
        return '"' . \str_replace('"', '""', $name) . '"';
    }

    #[DataProvider('schemaNames')]
    public function testTheOwnerReadsTheLedger(string $schema): void
    {
        $this->ledgerIn($schema);
        $owner = $this->connect((string) $this->isolated);
        $owner->getDBAdapter()->exec('SET search_path TO ' . self::ident($schema));

        $this->assertReadsApplied($owner, $schema);
    }

    #[DataProvider('schemaNames')]
    public function testAReadOnlyRoleReadsTheLedger(string $schema): void
    {
        $this->ledgerIn($schema);
        $role = $this->createRole();
        $this->pdo()->exec('GRANT USAGE ON SCHEMA ' . self::ident($schema) . " TO {$role}");
        $this->pdo()->exec('GRANT SELECT ON ALL TABLES IN SCHEMA ' . self::ident($schema) . " TO {$role}");

        $this->assertReadsApplied($this->roleIn($role, self::ident($schema)), $schema);
    }

    #[DataProvider('schemaNames')]
    public function testARoleWithoutUsageOnTheSchemaIsAReadFailure(string $schema): void
    {
        $this->ledgerIn($schema);
        $role = $this->createRole();
        $this->pdo()->exec('GRANT SELECT ON ALL TABLES IN SCHEMA ' . self::ident($schema) . " TO {$role}");
        $db = $this->roleIn($role, self::ident($schema));
        $before = $this->schemaFingerprint($schema);

        $this->readOnly($db, function () use ($db): void {
            foreach (\array_keys(self::readPaths()) as $method) {
                $this->assertReadFailure(fn () => $this->manager($db)->{$method}(), 'which this connection may not use (no USAGE)', $method);
            }
        });
        $this->assertSame($before, $this->schemaFingerprint($schema));
    }

    /** A ledger that does not exist reads as absent, with and without USAGE on the (empty) schema. */
    #[DataProvider('schemaNames')]
    public function testARealMissingLedgerIsAbsent(string $schema): void
    {
        $this->pdo()->exec('CREATE SCHEMA ' . self::ident($schema));
        $with = $this->createRole();
        $without = $this->createRole();
        $this->pdo()->exec('GRANT USAGE ON SCHEMA ' . self::ident($schema) . " TO {$with}");

        foreach ([$with, $without] as $role) {
            $db = $this->roleIn($role, self::ident($schema));
            $this->readOnly($db, function () use ($db): void {
                $this->assertSame(['pending'], \array_column($this->manager($db)->getStatus(), 'state'));
                $this->assertSame([self::FILE], \array_keys($this->manager($db)->getPending()));
            });
        }
        $this->assertSame([], $this->pdo()->query('SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = '
            . $this->pdo()->quote($schema))->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The split agrees with the server's own: current_schemas() lists the existing schemas of the same value. */
    public function testTheSplitMatchesTheServer(): void
    {
        $user = (string) $this->pdo()->query('SELECT CAST(current_user AS text)')->fetchColumn();
        foreach (['rz,app', 'rz"app', 'rz_upper', 'RzApp', $user] as $schema) {
            $this->pdo()->exec('CREATE SCHEMA ' . self::ident($schema));
        }
        $this->pdo()->exec('SET search_path TO "rz,app", "rz""app", RZ_Upper, "RzApp", "$user", rz_missing, public');

        $server = (string) $this->pdo()->query("SELECT current_setting('search_path')")->fetchColumn();
        $existing = $this->pdo()->query('SELECT unnest(current_schemas(false))')->fetchAll(PDO::FETCH_COLUMN);
        $mine = PostgresSearchPath::schemas($server, $user);
        $this->pdo()->exec('SET search_path TO public');

        $this->assertSame(['rz,app', 'rz"app', 'rz_upper', 'RzApp', $user, 'rz_missing', 'public'], $mine);
        $this->assertSame($existing, \array_values(\array_diff($mine, ['rz_missing'])));
    }

    /** A search_path the split cannot decide (a 64-byte name, which the server truncates) is a read failure, never absent. */
    public function testAnUndecidableSearchPathIsAReadFailure(): void
    {
        $role = $this->createRole();
        // As a string literal the value is stored verbatim; `SET search_path TO "<64 bytes>"` would be truncated first.
        $db = $this->roleIn($role, '\'"' . \str_repeat('r', 64) . '", public\'');

        $this->readOnly($db, function () use ($db): void {
            $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), 'cannot be decided reliably', 'getStatus');
        });
    }

    /** `$user` in search_path is the connected role's own schema; without USAGE there, that is a read failure. */
    public function testTheUserEntryIsTheRolesOwnSchema(): void
    {
        $role = $this->createRole();
        $this->ledgerIn($role);
        $this->pdo()->exec("GRANT SELECT ON ALL TABLES IN SCHEMA {$role} TO {$role}");
        $db = $this->asRole($role);
        $db->getDBAdapter()->exec('SET search_path TO "$user", public');

        $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), "schema '{$role}'", 'getStatus');
    }

    /**
     * CHANGELOG cost of the fail-closed rule (shared search_path): role B's search_path reaches role A's ledger in a
     * schema B may not use, so every status path fails for B until B's first migrate creates B's own ledger. After
     * that B's ledger resolves and wins over the hidden one, and A's ledger is untouched throughout.
     */
    public function testASharedSearchPathFailsUntilTheRolesFirstMigrateThenItsOwnLedgerWins(): void
    {
        $this->ledgerIn('ten_a');
        $this->pdo()->exec('CREATE SCHEMA ten_b');
        $role = $this->createRole();
        $this->pdo()->exec("GRANT USAGE, CREATE ON SCHEMA ten_b TO {$role}");
        $db = $this->roleIn($role, 'ten_a, ten_b');
        $before = $this->schemaFingerprint('ten_a');

        foreach (\array_keys(self::readPaths()) as $method) {
            $this->assertReadFailure(fn () => $this->manager($db)->{$method}(), "schema 'ten_a'", $method);
        }

        $this->assertSame([self::FILE], $this->manager($db)->migrate(), 'the way out: the role migrates once');
        $this->assertSame(['applied'], \array_column($this->manager($db)->getStatus(), 'state'), 'its own ledger wins');
        $this->assertTrue($this->manager($db)->isUpToDate());
        $this->assertSame($before, $this->schemaFingerprint('ten_a'));
    }

    #[DataProvider('userEntries')]
    public function testAUserEntryReachesTheRolesOwnSchemaLikeTheServer(string $searchPath, bool $reaches): void
    {
        $role = $this->createRole();
        $this->ledgerIn($role);
        $this->pdo()->exec("GRANT SELECT ON ALL TABLES IN SCHEMA {$role} TO {$role}");
        $db = $this->asRole($role);
        $this->rawPath($db, $searchPath);

        if ($reaches) {
            $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), "schema '{$role}'", 'getStatus');
            $this->pdo()->exec("GRANT USAGE ON SCHEMA {$role} TO {$role}");
            $this->assertSame(['applied'], \array_column($this->manager($db)->getStatus(), 'state'), 'the server resolves the entry to that schema');
        } else {
            $this->assertSame(['pending'], \array_column($this->manager($db)->getStatus(), 'state'), 'a literal "$USER" schema does not exist: absent');
        }
    }

    /** `$user` is current_user, not session_user: after SET ROLE it is the role set. */
    public function testTheUserEntryIsTheCurrentRoleAfterSetRole(): void
    {
        $session = $this->createRole();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT {$role} TO {$session}");
        $this->ledgerIn($role);
        $this->pdo()->exec("GRANT SELECT ON ALL TABLES IN SCHEMA {$role} TO {$role}");
        $db = $this->asRole($session);
        $db->getDBAdapter()->exec("SET ROLE {$role}");
        $this->rawPath($db, '"$user"');

        $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), "schema '{$role}'", 'getStatus');
    }

    #[DataProvider('serverSpellings')]
    public function testAHiddenLedgerSpelledTheServersWayIsAReadFailure(string $entry, string $schema): void
    {
        $this->ledgerIn($schema);
        $role = $this->createRole();
        $this->pdo()->exec('GRANT SELECT ON ALL TABLES IN SCHEMA ' . self::ident($schema) . " TO {$role}");
        $db = $this->asRole($role);
        $this->rawPath($db, $entry);

        $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), 'no USAGE', 'getStatus');
        $this->pdo()->exec('GRANT USAGE ON SCHEMA ' . self::ident($schema) . " TO {$role}");
        $this->assertSame(['applied'], \array_column($this->manager($db)->getStatus(), 'state'), 'the server resolves the entry to that schema');
    }

    #[DataProvider('emptyPaths')]
    public function testAnEmptySearchPathReadsAbsentLikeTheServer(string $searchPath): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $db = $this->asRole($role);
        $this->rawPath($db, $searchPath);

        $this->assertFalse($db->getDBAdapter()->query("SELECT to_regclass('razy_migrations') IS NOT NULL")->fetchColumn());
        $this->readOnly($db, function () use ($db): void {
            $this->assertSame(['pending'], \array_column($this->manager($db)->getStatus(), 'state'));
        });
    }

    /** Stores $value verbatim, as PGOPTIONS or postgresql.conf would (SET quotes it). */
    private function rawPath(Database $db, string $value): void
    {
        $db->getDBAdapter()->prepare("SELECT set_config('search_path', ?, false)")->execute([$value]);
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function assertReadsApplied(Database $db, string $schema): void
    {
        $before = $this->schemaFingerprint($schema);
        $this->readOnly($db, function () use ($db): void {
            $row = $this->manager($db)->getStatus()[0];
            $this->assertSame([self::FILE, 'applied', null], [$row['name'], $row['state'], $row['atomic']]);
            $this->assertSame([], $this->manager($db)->verifyChecksums());
            $this->assertSame([], $this->manager($db)->getPending());
            $this->assertTrue($this->manager($db)->isUpToDate());
        });
        $this->assertSame($before, $this->schemaFingerprint($schema));
    }

    /** Runs $reads while another session holds the runner lock: a status path that took it would time out. No write. */
    private function readOnly(Database $db, callable $reads): void
    {
        $from = \count($db->getQueried());
        MigrationLock::run($this->connect((string) $this->isolated), 'razy_migrations', self::SCOPE, 0, function () use ($db, $reads): void {
            $reads();
            $this->assertReadFailure(fn () => MigrationLock::run($db, 'razy_migrations', self::SCOPE, 0, static fn () => null), 'lock', 'the held runner lock');
        });
        $this->assertSame([], $this->writes($db), 'a status path wrote');
        $this->assertSame([], \preg_grep('/^\s*(ALTER|LOCK)\b/i', \array_slice($db->getQueried(), $from)));
    }

    /** The old (pre-atomic) ledger and its manifest, created by the owner in $schema. */
    private function ledgerIn(string $schema): void
    {
        $this->pdo()->exec('CREATE SCHEMA IF NOT EXISTS ' . self::ident($schema));
        $this->pdo()->exec('SET search_path TO ' . self::ident($schema));
        $this->createOldLedger();
        $this->pdo()->exec('SET search_path TO public');
    }

    private function roleIn(string $role, string $searchPath): Database
    {
        $db = $this->asRole($role);
        $db->getDBAdapter()->exec("SET search_path TO {$searchPath}");

        return $db;
    }

    /** Catalog rows of every relation in $schema, and the ledger and manifest rows with their row versions. */
    private function schemaFingerprint(string $schema): string
    {
        $pdo = $this->pdo();
        $parts = [\json_encode($pdo->query('SELECT c.relname, CAST(c.xmin AS text) AS x, c.relfilenode, c.relnatts FROM pg_class c '
            . 'JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ' . $pdo->quote($schema) . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC))];
        foreach (['razy_migrations', 'razy_migration_meta'] as $table) {
            $parts[] = \json_encode($pdo->query('SELECT CAST(xmin AS text) AS x, CAST(ctid AS text) AS c, * FROM ' . self::ident($schema) . ".{$table} ORDER BY 1, 2")
                ->fetchAll(PDO::FETCH_ASSOC));
        }

        return \implode("\n", $parts);
    }
}
