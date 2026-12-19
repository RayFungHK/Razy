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
 *    follows fails: a read failure, never a missing column.
 *  - mysql, mariadb: information_schema.tables / .columns, limited to
 *    DATABASE(). Known residual, NOT verified (no server was available):
 *    information_schema hides a table the role has no privilege on at all, so
 *    such a role reads the ledger as absent (every file pending) instead of
 *    failing. A role with any privilege on the table sees it, and the ledger
 *    SELECT then fails if it cannot read the columns.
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
     */
    public function tableExists(string $table): bool
    {
        $sql = match ($this->driverType()) {
            'pgsql' => 'SELECT 1 WHERE to_regclass(' . $this->literal($this->quote($table)) . ') IS NOT NULL',
            'mysql', 'mariadb' => 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() '
                . 'AND table_name = ' . $this->literal($table),
            default => "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = " . $this->literal($table),
        };

        return $this->database->execute($this->database->prepare($sql))->fetchAll() !== [];
    }

    private function driverType(): string
    {
        return $this->database->getDriverType() ?? 'sqlite';
    }

    /** Identifier quoting, the same rule as MigrationManager::quoteIdentifier(). */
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
