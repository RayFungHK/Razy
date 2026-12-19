<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Read-only access to the migration ledger for the status paths.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Database;

use Razy\Database;
use Razy\Exception\DatabaseException;

/**
 * Reads the migration ledger without writing anything (RZ-G1 status).
 *
 * The status paths (getStatus(), verifyChecksums(), getApplied(),
 * getPending(), isUpToDate(), `migrate --status`) take no runner lock, so
 * they must never create or alter a table. This reader issues only SELECTs:
 *
 *  - a missing ledger or manifest table reads as empty (every file pending);
 *  - a ledger without the `atomic` column is read without it (`atomic` null);
 *  - both facts come from a catalog query that SUCCEEDED and returned no row,
 *    never from a caught failure. Nothing here catches an exception: a failed
 *    read of any kind (permission, connection, query error, the catalog read
 *    itself) propagates as a read failure.
 *
 * Catalog queries, per driver type (the same type switch as the DDL of
 * MigrationManager::ensureTrackingTable()):
 *
 *  - pgsql: `to_regclass(<quoted name>)` for the table and
 *    `pg_catalog.pg_attribute` for the column. Both resolve the same relation
 *    as the unqualified ledger SELECT (search_path) and neither is filtered by
 *    table privileges, unlike information_schema. A role without privilege on
 *    the ledger therefore sees the table, and the ledger SELECT that always
 *    follows fails: a read failure, never a missing column. A role without
 *    USAGE on the ledger's schema gets NULL from to_regclass(); pg_class still
 *    shows the relation in that search_path schema, so that is a read failure
 *    too (postgresTableExists()), never a missing ledger. search_path is split
 *    by PostgresSearchPath (quoted names, commas and "" in names, $user); a
 *    value it cannot split reliably is a read failure as well.
 *  - mysql, mariadb: information_schema.tables / .columns, limited to
 *    DATABASE(). Known residuals, by reading only, NOT verified (no server was
 *    available): information_schema hides a table the role has no privilege
 *    on at all, and with no default database DATABASE() is NULL; in both cases
 *    the ledger reads as absent (every file pending) instead of failing. A role
 *    with any privilege on the table sees it, and the ledger SELECT then fails
 *    if it cannot read the columns.
 *  - any other type (sqlite, and a custom driver type, which also gets the
 *    SQLite DDL in ensureTrackingTable()): `sqlite_master` and
 *    `PRAGMA table_info`. A custom driver whose server cannot answer those is
 *    a read failure, never a missing table or column. No custom-driver
 *    catalog protocol exists.
 */
final class MigrationLedgerReader
{
    public function __construct(
        private readonly Database $database,
        private readonly string $ledgerTable,
        private readonly string $manifestTable,
        private readonly string $scope,
    ) {
    }

    /**
     * Ledger rows of this scope in id order, or [] when the ledger table does
     * not exist. Columns that older ledgers lack are read as their defaults,
     * the way the locked self-heal of ensureTrackingTable() would fill them:
     * no `scope` column means every row is a legacy '' row (visible only to
     * the '' scope, M0), no `checksum` means '' (unverifiable, M1), and no
     * `atomic` means null. `atomic` is the raw column value otherwise.
     *
     * @return list<array{migration: string, batch: int, executed_at: string|null, checksum: string, atomic: mixed}>
     */
    public function rows(): array
    {
        if (!$this->tableExists($this->ledgerTable)) {
            return [];
        }

        $present = $this->ledgerColumns();
        $select = ['migration', 'batch', 'executed_at'];
        $select[] = \in_array('checksum', $present, true) ? 'checksum' : "'' AS checksum";
        $select[] = \in_array('atomic', $present, true) ? 'atomic' : 'NULL AS atomic';
        $where = \in_array('scope', $present, true)
            ? 'scope = ' . $this->literal($this->scope)
            : ($this->scope === '' ? '1 = 1' : '1 = 0');
        $sql = 'SELECT ' . \implode(', ', $select) . " FROM {$this->quote($this->ledgerTable)} WHERE {$where} ORDER BY id ASC";

        $rows = [];
        foreach ($this->database->execute($this->database->prepare($sql))->fetchAll() as $row) {
            $rows[] = [
                'migration' => (string) $row['migration'],
                'batch' => (int) $row['batch'],
                'executed_at' => isset($row['executed_at']) ? (string) $row['executed_at'] : null,
                'checksum' => (string) ($row['checksum'] ?? ''),
                'atomic' => $row['atomic'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * The stored manifest hash of this scope, or null when the manifest table
     * does not exist or holds no row for the scope.
     */
    public function manifest(): ?string
    {
        if (!$this->tableExists($this->manifestTable)) {
            return null;
        }

        $sql = 'SELECT manifest FROM ' . $this->quote($this->manifestTable)
            . ' WHERE scope = ' . $this->literal($this->scope);
        // Every read here is drained with fetchAll(): a half-read statement keeps
        // a SQLite read lock that blocks another connection's writer.
        $rows = $this->database->execute($this->database->prepare($sql))->fetchAll();

        return $rows === [] ? null : (string) ($rows[0]['manifest'] ?? '');
    }

    /**
     * Whether the ledger table has the given column, from the catalog. False
     * also when the ledger table does not exist.
     */
    public function ledgerHasColumn(string $column): bool
    {
        return \in_array($column, $this->ledgerColumns(), true);
    }

    /**
     * Column names of the ledger table from the catalog; [] when it does not
     * exist. The query succeeds with no row for a missing table on every
     * built-in driver, so "absent" is never a caught failure.
     *
     * @return list<string>
     */
    public function ledgerColumns(): array
    {
        $table = $this->literal($this->ledgerTable);
        $sql = match ($this->driverType()) {
            'pgsql' => 'SELECT attname AS name FROM pg_catalog.pg_attribute WHERE attrelid = to_regclass('
                . $this->literal($this->quote($this->ledgerTable)) . ') AND attnum > 0 AND NOT attisdropped',
            'mysql', 'mariadb' => 'SELECT column_name AS name FROM information_schema.columns '
                . "WHERE table_schema = DATABASE() AND table_name = {$table}",
            default => "SELECT name FROM pragma_table_info({$table})",
        };
        $rows = $this->database->execute($this->database->prepare($sql))->fetchAll();

        return \array_values(\array_map(static fn (array $row): string => (string) ($row['name'] ?? $row['NAME'] ?? ''), $rows));
    }

    /**
     * Whether a table exists, from the catalog (see the class comment).
     *
     * @throws DatabaseException On PostgreSQL, when the name does not resolve
     *                           but a relation of that name sits in a
     *                           search_path schema the role cannot use
     */
    public function tableExists(string $table): bool
    {
        if ($this->driverType() === 'pgsql') {
            return $this->postgresTableExists($table);
        }

        $sql = match ($this->driverType()) {
            'mysql', 'mariadb' => 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() '
                . 'AND table_name = ' . $this->literal($table),
            default => "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = " . $this->literal($table),
        };

        return $this->database->execute($this->database->prepare($sql))->fetchAll() !== [];
    }

    /**
     * to_regclass() returns NULL, without an error, for a relation in a schema
     * the role has no USAGE on, exactly as for a missing one. So a NULL is read
     * as "absent" only when pg_class holds no relation of that name in a
     * search_path schema the role cannot use; otherwise it is a read failure
     * (fail closed: a privilege problem is never a missing ledger). The
     * search_path entries are split by PostgresSearchPath, which throws when
     * they cannot be decided reliably. A name that resolves wins: the ledger
     * the unqualified statements use is readable, whatever else is hidden.
     */
    private function postgresTableExists(string $table): bool
    {
        // `resolved` is an integer, so the answer does not depend on how the PDO driver returns a boolean.
        // No "::" casts: the statement compiler reads ":name" as a placeholder.
        $sql = 'SELECT CASE WHEN to_regclass(' . $this->literal($this->quote($table)) . ') IS NULL THEN 0 ELSE 1 END AS resolved, '
            . "current_setting('search_path') AS search_path, CAST(current_user AS text) AS user_name, "
            . "pg_catalog.pg_encoding_max_length(pg_catalog.pg_char_to_encoding(current_setting('server_encoding'))) AS server_max, "
            . "upper(current_setting('client_encoding')) AS client_encoding";
        $row = $this->database->execute($this->database->prepare($sql))->fetchAll()[0] ?? [];
        if ((int) ($row['resolved'] ?? 0) === 1) {
            return true;
        }

        // Unquoted non-ASCII is undecidable where the server lower-cases by locale (single-byte server encoding) or
        // where a client encoding has ASCII-range trail bytes that A-Z lower-casing could change.
        $highBit = (int) ($row['server_max'] ?? 0) === 1
            || \in_array($row['client_encoding'] ?? '', ['SJIS', 'SHIFT_JIS_2004', 'BIG5', 'GBK', 'UHC', 'GB18030', 'JOHAB'], true);
        $schemas = PostgresSearchPath::schemas((string) ($row['search_path'] ?? ''), (string) ($row['user_name'] ?? ''), $highBit);
        if ($schemas === []) {
            return false;
        }
        $sql = 'SELECT string_agg(n.nspname, \', \') AS hidden FROM pg_catalog.pg_class c '
            . 'JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE c.relname = ' . $this->literal($table)
            . " AND NOT pg_catalog.has_schema_privilege(n.oid, 'USAGE') AND n.nspname IN ("
            . \implode(', ', \array_map($this->literal(...), $schemas)) . ')';
        $hidden = $this->database->execute($this->database->prepare($sql))->fetchAll()[0]['hidden'] ?? null;

        if ($hidden !== null) {
            throw new DatabaseException("Migration status cannot read table '{$table}': it exists in schema '{$hidden}', "
                . 'which this connection may not use (no USAGE). A privilege problem is not a missing ledger.');
        }

        return false;
    }

    private function driverType(): string
    {
        return $this->database->getDriverType() ?? 'sqlite';
    }

    /**
     * Identifier quoting with an embedded quote character doubled. This is NOT
     * the same as MigrationManager::quoteIdentifier() and its DDL, which do not
     * escape; the two differ only for a table prefix containing a quote
     * character, which the manager's DDL cannot handle in the first place.
     */
    private function quote(string $name): string
    {
        $type = $this->driverType();
        if ($type === 'mysql' || $type === 'mariadb') {
            return '`' . \str_replace('`', '``', $name) . '`';
        }

        return '"' . \str_replace('"', '""', $name) . '"';
    }

    private function literal(string $value): string
    {
        return (string) $this->database->getDBAdapter()?->quote($value);
    }
}
