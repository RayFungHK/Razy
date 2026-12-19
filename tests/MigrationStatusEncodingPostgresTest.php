<?php

declare(strict_types=1);

namespace Razy\Tests;

use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Razy\Database;
use Razy\Database\MigrationLedgerReader;
use Razy\Database\PostgresSearchPath;

/**
 * RZ-G1 status (PR 1) on real PostgreSQL: the encodings where an unquoted
 * non-ASCII search_path entry cannot be lower-cased reliably fail closed (a
 * read failure, never "absent"): a single-byte server encoding, where the
 * server lower-cases by its locale, and a client encoding with ASCII-range
 * trail bytes. In a UTF-8 database with a UTF-8 client the same entry is
 * decided (A-Z only, as the server does). Isolation: PostgresIsolationTrait;
 * the LATIN1 database is named rzg1_<16 hex> and dropped by this test.
 */
#[CoversClass(MigrationLedgerReader::class)]
#[CoversClass(PostgresSearchPath::class)]
#[Group('migration-status')]
class MigrationStatusEncodingPostgresTest extends TestCase
{
    use MigrationLedgerPostgresTrait;

    public function testASingleByteServerEncodingMakesAnUnquotedNonAsciiEntryAReadFailure(): void
    {
        $name = 'rzg1_' . \bin2hex(\random_bytes(8));
        try {
            $this->admin?->getDBAdapter()->exec('CREATE DATABASE "' . $name . "\" ENCODING 'LATIN1' LC_COLLATE 'C' LC_CTYPE 'C' TEMPLATE template0");
        } catch (PDOException) {
            $this->markTestSkipped('the server cannot create a LATIN1 database');
        }
        try {
            $db = $this->connect($name);
            $this->assertSame('1', (string) $db->getDBAdapter()->query("SELECT pg_encoding_max_length(pg_char_to_encoding(current_setting('server_encoding')))")->fetchColumn());

            $this->rawPath($db, '"ÉCOLE", public');
            $this->assertSame([], $this->reader($db)->rows(), 'quoted: decided, absent');
            $this->rawPath($db, 'ÉCOLE, public');
            $this->assertReadFailure(fn () => $this->reader($db)->rows(), 'may lower-case by locale', 'rows');
            unset($db);
        } finally {
            $this->retry(fn () => $this->admin?->getDBAdapter()->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)'), "database {$name}");
        }
    }

    public function testAClientEncodingWithAsciiTrailBytesMakesAnUnquotedNonAsciiEntryAReadFailure(): void
    {
        $db = $this->asRole($this->createRole());
        $this->rawPath($db, 'ソ, public');
        $this->assertSame([], $this->reader($db)->rows(), 'UTF-8 client: decided, absent');

        $db->getDBAdapter()->exec("SET client_encoding TO 'SJIS'");
        $this->assertReadFailure(fn () => $this->reader($db)->rows(), 'may lower-case by locale', 'rows');
        $db->getDBAdapter()->exec("SET client_encoding TO 'UTF8'");
    }

    private function reader(Database $db): MigrationLedgerReader
    {
        return new MigrationLedgerReader($db, 'razy_migrations', 'razy_migration_meta', self::SCOPE);
    }

    private function rawPath(Database $db, string $value): void
    {
        $db->getDBAdapter()->prepare("SELECT set_config('search_path', ?, false)")->execute([$value]);
    }
}
