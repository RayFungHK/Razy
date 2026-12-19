<?php

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database\MigrationLedgerReader;
use Razy\Database\MigrationManager;

/**
 * RZ-G1 status (PR 1) on real PostgreSQL, by ROLE and PRIVILEGE: a privilege
 * the connection lacks is a read failure, never a missing table or column.
 * Also the upgrade rule: the first locked migrate adds `atomic`, which needs
 * the ledger's owner; a non-owner fails before any migration file runs.
 * Isolation: PostgresIsolationTrait.
 */
#[CoversClass(MigrationLedgerReader::class)]
#[CoversClass(MigrationManager::class)]
#[Group('migration-status')]
class MigrationStatusPrivilegePostgresTest extends TestCase
{
    use MigrationLedgerPostgresTrait;

    /** Case (b): no privilege on the ledger. The catalog still sees the table and its columns; the SELECT fails. */
    #[DataProvider('readPaths')]
    public function testARoleWithoutPrivilegeOnTheLedgerIsAReadFailure(string $method): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $db = $this->asRole($role);
        $reader = new MigrationLedgerReader($db, 'razy_migrations', 'razy_migration_meta', self::SCOPE);
        $this->assertTrue($reader->tableExists('razy_migrations'), 'the catalog is not privilege-filtered');
        $this->assertContains('migration', $reader->ledgerColumns());

        $this->assertReadFailure(fn () => $this->manager($db)->{$method}(), 'permission denied', $method);
    }

    /**
     * SELECT on the ledger but no USAGE on its schema: to_regclass() answers NULL, as for a missing table. The reader
     * finds the table in pg_class under a search_path schema it may not use and fails; it never reads "no ledger".
     */
    #[DataProvider('readPaths')]
    public function testALedgerInASchemaTheRoleMayNotUseIsAReadFailureNeverAbsent(string $method): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON ALL TABLES IN SCHEMA public TO {$role}");
        $this->pdo()->exec('REVOKE ALL ON SCHEMA public FROM PUBLIC');
        $before = $this->fingerprint();
        $db = $this->asRole($role);

        $this->assertReadFailure(fn () => $this->manager($db)->{$method}(), "schema 'public', which this connection may not use (no USAGE)", $method);
        $this->assertSame([], $this->writes($db));
        $this->assertSame($before, $this->fingerprint());
    }

    public function testTheSchemaRuleLeavesAMissingLedgerAbsent(): void
    {
        $role = $this->createRole();
        $this->pdo()->exec('CREATE SCHEMA rz_hidden');
        $this->pdo()->exec('CREATE TABLE rz_hidden.razy_migrations (id integer)');
        $this->pdo()->exec('REVOKE ALL ON SCHEMA public FROM PUBLIC');
        $reader = new MigrationLedgerReader($this->asRole($role), 'razy_migrations', 'razy_migration_meta', self::SCOPE);

        // A table of that name only in a schema outside search_path is not the ledger: absent, as before.
        $this->assertFalse($reader->tableExists('razy_migrations'));
        $this->assertSame([], $reader->rows());
    }

    /** isUpToDate() answers true from a readable, matching manifest without reading the ledger rows (CHANGELOG). */
    public function testIsUpToDateAnswersFromAMatchingManifestWithoutReadingTheLedger(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migration_meta TO {$role}");
        $db = $this->asRole($role);

        $this->assertTrue($this->manager($db)->isUpToDate());
        $this->assertReadFailure(fn () => $this->manager($db)->getPending(), 'permission denied', 'getPending');
        $this->pdo()->exec('UPDATE razy_migration_meta SET manifest = \'stale\'');
        $this->assertReadFailure(fn () => $this->manager($db)->isUpToDate(), 'permission denied', 'isUpToDate');
    }

    /** Case (b): the catalog result itself cannot be read (pg_attribute revoked in this database). */
    public function testARoleThatCannotReadTheColumnCatalogIsAReadFailureNeverAMissingColumn(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $this->pdo()->exec('REVOKE SELECT ON pg_catalog.pg_attribute FROM PUBLIC');
        $db = $this->asRole($role);
        $this->assertSame(1, (int) $db->getDBAdapter()->query('SELECT count(*) FROM razy_migrations')->fetchColumn(), 'case (c): the role CAN select the ledger');

        $this->assertReadFailure(fn () => $this->manager($db)->getStatus(), 'pg_attribute', 'getStatus');
        $this->assertReadFailure(fn () => $this->manager($db)->verifyChecksums(), 'pg_attribute', 'verifyChecksums');
    }

    /** Case (b): the table lookup function is not executable. */
    public function testARoleThatCannotResolveTheTableIsAReadFailureNeverAMissingTable(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $this->pdo()->exec('REVOKE EXECUTE ON FUNCTION pg_catalog.to_regclass(text) FROM PUBLIC');

        $this->assertReadFailure(fn () => $this->manager($this->asRole($role))->getStatus(), 'to_regclass', 'getStatus');
    }

    /** Column privileges without `atomic`: the catalog shows the column, selecting it is refused, so a read failure. */
    public function testColumnPrivilegesWithoutTheAtomicColumnAreAReadFailureNotNull(): void
    {
        $this->manager($this->owner)->migrate();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT (id, migration, batch, executed_at, scope, checksum) ON razy_migrations TO {$role}");

        $this->assertReadFailure(fn () => $this->manager($this->asRole($role))->getStatus(), 'permission denied', 'getStatus');
    }

    /**
     * Upgrade rule (CHANGELOG): (a) the first locked migrate on an old ledger adds `atomic`, and ALTER TABLE needs the
     * owner, so a role with schema CREATE and ledger DML only fails with "must be owner" before any file runs;
     * (b) the owner runs migrate once and back-fills the column; (c) the same non-owner then migrates normally and
     * sends no ALTER TABLE at all, so (d) ownership is needed for that first run only.
     */
    public function testOnlyTheFirstMigrateAfterTheUpgradeNeedsTheLedgerOwner(): void
    {
        $this->createOldLedger();
        $this->writeMigration('2026_12_19_000002_RzStatusNext', 'CREATE TABLE rz_status_b (id integer PRIMARY KEY)');
        $role = $this->nonOwner();
        $before = $this->fingerprint();

        $this->assertReadFailure(fn () => $this->manager($this->asRole($role))->migrate(), 'must be owner of table razy_migrations', '(a) migrate');
        $this->assertNotContains('rz_status_b', $this->userTables(), '(a) a migration file ran');
        $this->assertSame($before, $this->fingerprint(), '(a) the ledger changed');

        $owner = $this->connect((string) $this->isolated);
        $this->manager($owner)->migrate();
        $this->assertCount(1, \preg_grep('/^ALTER TABLE .*atomic/i', $owner->getQueried()), '(b) the owner run added the column');
        $this->assertSame([], $this->manager($owner)->getPending());

        $this->writeMigration('2026_12_19_000003_RzStatusLast', 'CREATE TABLE rz_status_c (id integer PRIMARY KEY)');
        $db = $this->asRole($role);
        $this->assertSame(['2026_12_19_000003_RzStatusLast'], $this->manager($db)->migrate(), '(c) the non-owner migrates');
        $this->assertSame([], \preg_grep('/^\s*ALTER\b/i', $db->getQueried()), '(c) the non-owner sent an ALTER');
        $this->assertNotSame($role, $this->pdo()->query("SELECT pg_get_userbyid(relowner) FROM pg_class WHERE oid = 'razy_migrations'::regclass")
            ->fetchColumn(), '(d) the role does not own the ledger');
    }

    /**
     * N5 (measured): a rollback is a locked run too, and runs the same heal. A non-owner whose first locked run after
     * the upgrade is a rollback fails with "must be owner" before any down() runs, ledger unchanged. After the owner's
     * one run, the same non-owner rolls back with no ALTER.
     */
    public function testAFirstRollbackByANonOwnerFailsBeforeAnyDownLikeTheFirstMigrate(): void
    {
        $marker = $this->migrationDir() . '/down-ran';
        \file_put_contents($this->migrationDir() . '/' . self::FILE . '.php', "<?php\nreturn new class extends \\Razy\\Database\\Migration {\n"
            . "    public function up(\\Razy\\Database\\SchemaBuilder \$schema): void { \$schema->raw('CREATE TABLE rz_status_a (id integer PRIMARY KEY)'); }\n"
            . '    public function down(\Razy\Database\SchemaBuilder $schema): void { file_put_contents(' . \var_export($marker, true) . ", 'ran'); }\n};\n");
        $this->createOldLedger();
        $role = $this->nonOwner();
        $before = $this->fingerprint();

        $this->assertReadFailure(fn () => $this->manager($this->asRole($role))->rollback(), 'must be owner of table razy_migrations', 'rollback');
        $this->assertFileDoesNotExist($marker, 'a down() ran');
        $this->assertSame($before, $this->fingerprint(), 'the ledger changed');

        $this->assertSame([], $this->manager($this->connect((string) $this->isolated))->migrate(), 'the owner runs once');
        $db = $this->asRole($role);
        $this->assertSame([self::FILE], $this->manager($db)->rollback());
        $this->assertFileExists($marker);
        $this->assertSame([], \preg_grep('/^\s*ALTER\b/i', $db->getQueried()), 'the non-owner sent an ALTER');
    }

    /** A role with schema USAGE and CREATE, ledger and manifest DML and the sequences, but no ownership. */
    private function nonOwner(): string
    {
        $role = $this->createRole();
        $this->pdo()->exec("GRANT USAGE, CREATE ON SCHEMA public TO {$role}");
        $this->pdo()->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON razy_migrations, razy_migration_meta TO {$role}");
        $this->pdo()->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");

        return $role;
    }
}
