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
use Razy\Database\MigrationManager;
use Razy\Database\Query;
use Razy\Database\Statement;

/**
 * RZ-G1 status (PR 1) on real PostgreSQL: read-only status paths, the ledger
 * `atomic` column and an old ledger without it, read by its owner and by a
 * read-only role. Read failures by role and privilege are in
 * MigrationStatusPrivilegePostgresTest. Isolation: PostgresIsolationTrait.
 */
#[CoversClass(MigrationLedgerReader::class)]
#[CoversClass(MigrationManager::class)]
#[Group('migration-status')]
class MigrationStatusPostgresTest extends TestCase
{
    use MigrationLedgerPostgresTrait;

    #[DataProvider('readPaths')]
    public function testAStatusPathOnAFreshDatabaseCreatesNothing(string $method): void
    {
        $this->manager($this->owner)->{$method}();

        $this->assertSame([], $this->userTables(), "{$method}() created a table");
        $this->assertSame([], $this->writes($this->owner), "{$method}() issued DDL or a write");
    }

    public function testMigrateCreatesANullableSmallintAtomicColumnAndWritesNull(): void
    {
        $manager = $this->manager($this->owner);
        $manager->migrate();

        $type = $this->pdo()->query("SELECT format_type(atttypid, atttypmod) || '/' || (NOT attnotnull)::text FROM pg_attribute "
            . "WHERE attrelid = 'razy_migrations'::regclass AND attname = 'atomic'")->fetchColumn();
        $this->assertSame('smallint/true', $type);
        $this->assertSame([true], $this->pdo()->query('SELECT atomic IS NULL FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));
        $row = $manager->getStatus()[0];
        $this->assertSame(['applied', null], [$row['state'], $row['atomic']]);
    }

    /** PR 1 claims no atomicity: a value already in the column (a later release, a hand edit) still reads null. */
    public function testAnAtomicValueInTheLedgerStillReadsNull(): void
    {
        $manager = $this->manager($this->owner);
        $manager->migrate();
        $this->pdo()->exec('UPDATE razy_migrations SET atomic = 1');

        $this->assertNull($manager->getStatus()[0]['atomic']);
    }

    /** Case (a), as the table owner: the column is absent, status reads null, nothing is altered or written. */
    public function testAnOldLedgerReadByItsOwnerIsNullAndUnchanged(): void
    {
        $this->createOldLedger();
        $before = $this->fingerprint();

        $this->assertOldLedgerReadsNull($this->owner);
        $this->assertSame([], $this->writes($this->owner), 'a status path issued DDL or a write');
        $this->assertSame($before, $this->fingerprint(), 'the old ledger changed (definition, rows or catalog row)');
    }

    /** Case (a), as a role that may read the ledger and the catalog, nothing more. */
    public function testAnOldLedgerReadByAReadOnlyRoleIsNullAndUnchanged(): void
    {
        $this->createOldLedger();
        $role = $this->createRole();
        $this->pdo()->exec("GRANT SELECT ON razy_migrations, razy_migration_meta TO {$role}");
        $before = $this->fingerprint();

        $this->assertOldLedgerReadsNull($this->asRole($role));
        $this->assertSame($before, $this->fingerprint());
    }

    public function testALedgerQueryErrorIsAReadFailure(): void
    {
        $this->pdo()->exec('CREATE TABLE razy_migrations (id serial PRIMARY KEY, migration text, scope text, checksum text)');

        $this->assertReadFailure(fn () => $this->manager($this->owner)->getStatus(), 'batch', 'getStatus');
    }

    public function testTheNextLockedMigrateAddsTheColumnToAnOldLedger(): void
    {
        $this->createOldLedger();

        $this->assertSame([], $this->manager($this->owner)->migrate());

        $this->assertSame(1, (int) $this->pdo()->query("SELECT count(*) FROM pg_attribute WHERE attrelid = 'razy_migrations'::regclass AND attname = 'atomic'")->fetchColumn());
        $this->assertSame([true], $this->pdo()->query('SELECT atomic IS NULL FROM razy_migrations')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Another runner adds the column between the catalog read and the ALTER: `IF NOT EXISTS` makes that a no-op, not a failure. */
    public function testAColumnAddedJustBeforeTheLockedAlterIsNotAFailure(): void
    {
        $this->createOldLedger();
        $db = new class('rz_status_race_' . \bin2hex(\random_bytes(4))) extends Database {
            public bool $raced = false;

            public function execute(Statement $statement): Query
            {
                if (!$this->raced && \preg_match('/^ALTER TABLE .* ADD COLUMN .*atomic/i', $statement->getSyntax()) === 1) {
                    $this->raced = true;
                    $this->getDBAdapter()->exec('ALTER TABLE razy_migrations ADD COLUMN atomic SMALLINT NULL');
                }

                return parent::execute($statement);
            }
        };
        $this->assertTrue($db->connectWithDriver('pgsql', $this->connection()));

        $this->assertSame([], $this->manager($db)->migrate());
        $this->assertTrue($db->raced, 'the race was not injected');
        $this->assertNull($this->manager($db)->getStatus()[0]['atomic']);
    }

    private function assertOldLedgerReadsNull(Database $db): void
    {
        $manager = $this->manager($db);
        $row = $manager->getStatus()[0];

        $this->assertSame([self::FILE, true, 'applied', null], [$row['name'], $row['applied'], $row['state'], $row['atomic']]);
        $this->assertSame([], $manager->verifyChecksums());
        $this->assertSame([self::FILE], $manager->getApplied());
        $this->assertSame([], $manager->getPending());
        $this->assertTrue($manager->isUpToDate());
        $this->assertSame([], $this->writes($db));
    }
}
