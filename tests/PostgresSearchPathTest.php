<?php

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Database\PostgresSearchPath;
use Razy\Exception\DatabaseException;

/**
 * RZ-G1 status (PR 1): splitting a PostgreSQL search_path value into schema
 * names by the server's identifier-list rules, and failing on a value that
 * cannot be split reliably (no server needed; the live contrast cases are in
 * MigrationStatusSearchPathPostgresTest).
 */
#[CoversClass(PostgresSearchPath::class)]
class PostgresSearchPathTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function values(): array
    {
        return [
            'server default' => ['"$user", public', ['rz_demo_role', 'public']],
            'unquoted $user' => ['$user,public', ['rz_demo_role', 'public']],
            'empty' => ['', []],
            'blank' => ['  ', []],
            'unquoted is lower-cased' => ['RzApp, Public', ['rzapp', 'public']],
            'quoted keeps case' => ['"RzApp"', ['RzApp']],
            'comma inside quotes' => ['"rz,app", public', ['rz,app', 'public']],
            'doubled quote' => ['"rz""app"', ['rz"app']],
            'quote inside an unquoted name' => ['rz"app', ['rz"app']],
            'space inside quotes' => ['"rz app" ,public', ['rz app', 'public']],
            'quoted $user literal text' => ['"$user"', ['rz_demo_role']],
            'not $user' => ['"$User"', ['$User']],
            'tabs and newlines around entries' => ["\tten_a ,\n ten_b ", ['ten_a', 'ten_b']],
            '63 bytes' => [\str_repeat('a', 63), [\str_repeat('a', 63)]],
            // Measured on PostgreSQL 16 (set_config() + current_schemas(false)):
            'unquoted $USER is the user (lower-cased first)' => ['$USER, public', ['rz_demo_role', 'public']],
            'unquoted $User is the user' => ['$User', ['rz_demo_role']],
            'quoted "$USER" stays literal' => ['"$USER"', ['$USER']],
            'vertical tab is part of a name' => ["\vten, ten\v", ["\vten", "ten\v"]],
            'form feed and carriage return are whitespace' => ["\ften\r,\rpublic\f", ['ten', 'public']],
            'non-ASCII is not lower-cased' => ['ÉCOLE', ['École']],
            'empty quoted name names no schema' => ['"", public', ['public']],
            'only an empty quoted name' => ['""', []],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function undecidable(): array
    {
        return [
            'unclosed quote' => ['"rz,app'],
            'empty entry' => ['ten_a,,ten_b'],
            'leading comma' => [',ten_a'],
            'trailing comma' => ['ten_a,'],
            'text after a quoted name' => ['"rz"app'],
            'two names without a comma' => ['ten_a ten_b'],
            'longer than 63 bytes (server truncates)' => [\str_repeat('a', 64)],
            'quoted longer than 63 bytes' => ['"' . \str_repeat('b', 64) . '"'],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('values')]
    public function testItSplitsLikeTheServer(string $setting, array $expected): void
    {
        $this->assertSame($expected, PostgresSearchPath::schemas($setting, 'rz_demo_role'));
    }

    #[DataProvider('undecidable')]
    public function testAValueThatCannotBeSplitReliablyIsAReadFailure(string $setting): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('read failure, not a missing ledger');

        PostgresSearchPath::schemas($setting, 'rz_demo_role');
    }

    /** Where the encoding makes non-ASCII lower-casing uncertain, an unquoted non-ASCII name is a read failure. */
    public function testAnUnquotedNonAsciiNameIsUndecidableWhereTheEncodingSaysSo(): void
    {
        $this->assertSame(['École'], PostgresSearchPath::schemas('ÉCOLE', 'u'));
        $this->assertSame(['ÉCOLE', 'public'], PostgresSearchPath::schemas('"ÉCOLE", public', 'u', true), 'quoted: never lower-cased');
        $this->assertSame(['ten', 'u'], PostgresSearchPath::schemas('TEN, $USER', 'u', true), 'ASCII: decidable');

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('may lower-case by locale');
        PostgresSearchPath::schemas('ÉCOLE', 'u', true);
    }
}
