<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * Database migration manager for schema versioning.
 *
 *
 * @license MIT
 */

namespace Razy\Database;

use InvalidArgumentException;
use Razy\Database;
use Razy\Exception\DatabaseException;
use Throwable;

/**
 * Manages database migration discovery, tracking, execution, and rollback.
 *
 * The MigrationManager discovers migration files from registered directories,
 * tracks applied migrations in a database table, runs pending migrations,
 * and supports rolling back by batch or resetting entirely.
 *
 * Migration files must:
 *   - Follow the naming convention: YYYY_MM_DD_HHMMSS_DescriptionName.php
 *   - Return a Migration instance (typically via anonymous class)
 *
 * Tracking table schema (razy_migrations):
 *   - id: Auto-incrementing primary key
 *   - migration: Migration filename (unique identifier)
 *   - batch: Batch number (incremented per migrate() call)
 *   - executed_at: Timestamp of execution
 *   - scope, checksum: see M0 and M1 below
 *   - atomic: NULL (unknown). This release writes NULL for every row and
 *     claims no atomicity for any file (RZ-G1 status).
 *
 * Status reads (getStatus(), verifyChecksums(), getApplied(), getPending(),
 * isUpToDate()) take no lock and never write: they go through
 * MigrationLedgerReader, a missing table reads as empty, and only the locked
 * migrate()/rollback()/reset() create or alter the tracking tables.
 *
 * Usage:
 *   $manager = new MigrationManager($database);                  // legacy '' scope
 *   $manager = new MigrationManager($database, 'vendor/module'); // module scope (M0)
 *   $manager->addPath('/path/to/migrations');
 *   $manager->migrate();           // Run all pending (fails loud on checksum drift, M1)
 *   $manager->migrate(force: true) // explicit escape hatch (operator decision only)
 *   $manager->rollback();          // Rollback last batch (of THIS scope)
 *   $manager->rollback(2);         // Rollback last 2 batches
 *   $manager->reset();             // Rollback everything (this scope)
 *   $status = $manager->getStatus(); // Get migration status
 *
 * Scope (M0, dossier MIGRATION-GOVERNANCE.md E4): one Database can host many
 * modules; every manager used to share one tracking table with no owner, so
 * module A's rollback() batch selection could (and was designed to) delete
 * module B's tracking rows while B's tables remained. Rows now carry a
 * `scope` (module code, auto-filled by Controller::getMigrationManager) and
 * every read/write filters by it. Pre-M0 rows keep scope '' and are visible
 * only to scope-'' managers — strict, no silent adoption.
 *
 * Checksum (M1): each applied migration records sha256 of its file bytes;
 * migrate() re-hashes every checksummed applied file before running pending
 * work — an edited applied file (the classic "developer owns migrations"
 * incident) throws instead of silently rewriting history. Rows predating M1
 * have an empty checksum and are NOT verifiable (stated, not guessed).
 */
class MigrationManager
{
    /** @var string Name of the migration tracking table (without prefix) */
    public const TRACKING_TABLE = 'razy_migrations';

    /**
     * Fast-path manifest table (M4): one row per scope holding the combined
     * hash of every discovered migration FILE (name + content sha256).
     * A matching manifest proves the exact state a completed migrate() left
     * behind — no applied-rows SELECT, no per-file re-hashing pass needed.
     * rollback()/reset() invalidate the row so pending work resurfaces.
     */
    public const MANIFEST_TABLE = 'razy_migration_meta';

    /** @var string Regex pattern for valid migration filenames */
    public const MIGRATION_FILENAME_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_\w+\.php$/';

    /** @var int Default runner lock timeout in seconds */
    public const DEFAULT_LOCK_TIMEOUT = 30;

    /** @var SchemaBuilder Schema builder instance for migration execution */
    private SchemaBuilder $schema;

    /** @var string[] Registered migration directory paths */
    private array $migrationPaths = [];

    /** @var bool Whether the tracking table has been verified/created */
    private bool $trackingTableReady = false;

    /** @var int Seconds to wait for the driver-aware runner lock */
    private int $lockTimeout = self::DEFAULT_LOCK_TIMEOUT;

    /**
     * MigrationManager constructor.
     *
     * @param Database $database The connected database instance
     * @param string $scope Owner identity (module code) recorded on every
     *                      applied row and filtered on every read. Default ''
     *                      = legacy behaviour (pre-M0 single-owner tables).
     * @param int $lockTimeout Non-negative runner lock wait timeout in seconds
     *
     * @throws InvalidArgumentException If $lockTimeout is negative
     */
    public function __construct(
        private readonly Database $database,
        private readonly string $scope = '',
        int $lockTimeout = self::DEFAULT_LOCK_TIMEOUT,
    ) {
        $this->setLockTimeout($lockTimeout);
        $this->schema = new SchemaBuilder($database);
    }

    /**
     * Get the ownership scope this manager reads and writes.
     */
    public function getScope(): string
    {
        return $this->scope;
    }

    /**
     * Set the runner lock timeout in seconds (0 = fail immediately if locked).
     *
     * @throws InvalidArgumentException If $seconds is negative
     */
    public function setLockTimeout(int $seconds): static
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException("Lock timeout must be a non-negative integer, got {$seconds}.");
        }

        $this->lockTimeout = $seconds;

        return $this;
    }

    /**
     * Get the runner lock timeout in seconds.
     */
    public function getLockTimeout(): int
    {
        return $this->lockTimeout;
    }

    /**
     * Register a directory path for migration file discovery.
     *
     * Multiple paths can be registered. Duplicate paths are ignored.
     *
     * @param string $path Absolute path to a directory containing migration files
     *
     * @return static
     */
    public function addPath(string $path): static
    {
        $path = \rtrim(\str_replace('\\', '/', $path), '/');
        if (!\in_array($path, $this->migrationPaths, true)) {
            $this->migrationPaths[] = $path;
        }

        return $this;
    }

    /**
     * Get all registered migration paths.
     *
     * @return string[]
     */
    public function getPaths(): array
    {
        return $this->migrationPaths;
    }

    /**
     * Ensure the migration tracking table exists.
     *
     * Creates the table on first call. Uses driver-appropriate DDL
     * for MySQL, PostgreSQL, and SQLite.
     *
     * This writes (DDL). Inside the manager it runs only under the runner
     * lock, from migrate(), rollback() and reset(); no status read calls it
     * (RZ-G1 status). It stays public for compatibility: a caller that uses
     * it directly runs DDL without the lock, as before.
     */
    public function ensureTrackingTable(): void
    {
        if ($this->trackingTableReady) {
            return;
        }

        $tableName = $this->qualifiedTableName();

        // Use driver-specific DDL for the tracking table
        $driverType = $this->database->getDriverType() ?? 'sqlite';
        $sql = match ($driverType) {
            'mysql', 'mariadb' => "CREATE TABLE IF NOT EXISTS `{$tableName}` ("
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
                . '`migration` VARCHAR(255) NOT NULL, '
                . '`batch` INT NOT NULL, '
                . '`executed_at` DATETIME DEFAULT CURRENT_TIMESTAMP, '
                . '`scope` VARCHAR(190) NOT NULL DEFAULT \'\', '
                . '`checksum` VARCHAR(64) NOT NULL DEFAULT \'\''
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'pgsql' => "CREATE TABLE IF NOT EXISTS \"{$tableName}\" ("
                . '"id" SERIAL PRIMARY KEY, '
                . '"migration" VARCHAR(255) NOT NULL, '
                . '"batch" INTEGER NOT NULL, '
                . '"executed_at" TIMESTAMP DEFAULT CURRENT_TIMESTAMP, '
                . '"scope" VARCHAR(190) NOT NULL DEFAULT \'\', '
                . '"checksum" VARCHAR(64) NOT NULL DEFAULT \'\''
                . ')',
            default => "CREATE TABLE IF NOT EXISTS \"{$tableName}\" ("
                . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
                . '"migration" VARCHAR(255) NOT NULL, '
                . '"batch" INTEGER NOT NULL, '
                . '"executed_at" DATETIME DEFAULT CURRENT_TIMESTAMP, '
                . '"scope" VARCHAR(190) NOT NULL DEFAULT \'\', '
                . '"checksum" VARCHAR(64) NOT NULL DEFAULT \'\''
                . ')',
        };

        $this->database->execute($this->database->prepare($sql));

        // `atomic` is never in the CREATE: the same locked ALTER adds it to new and old tables alike.
        $this->healTrackingColumns($driverType, $tableName);

        // M4 manifest table (same memo: one DDL pass per instance)
        $metaTable = $this->qualifiedManifestName();
        $metaSql = match ($driverType) {
            'mysql', 'mariadb' => "CREATE TABLE IF NOT EXISTS `{$metaTable}` ("
                . '`scope` VARCHAR(190) NOT NULL PRIMARY KEY, '
                . '`manifest` VARCHAR(64) NOT NULL, '
                . '`updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'pgsql' => "CREATE TABLE IF NOT EXISTS \"{$metaTable}\" ("
                . '"scope" VARCHAR(190) NOT NULL PRIMARY KEY, '
                . '"manifest" VARCHAR(64) NOT NULL, '
                . '"updated_at" TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
                . ')',
            default => "CREATE TABLE IF NOT EXISTS \"{$metaTable}\" ("
                . '"scope" VARCHAR(190) NOT NULL PRIMARY KEY, '
                . '"manifest" VARCHAR(64) NOT NULL, '
                . '"updated_at" DATETIME DEFAULT CURRENT_TIMESTAMP'
                . ')',
        };
        $this->database->execute($this->database->prepare($metaSql));

        $this->trackingTableReady = true;
    }

    /**
     * Discover all migration files from registered paths.
     *
     * Scans all registered directories for PHP files matching the
     * migration filename pattern. Returns filenames sorted alphabetically
     * (timestamp prefix ensures chronological order).
     *
     * @return array<string, string> Map of migration name => absolute file path
     */
    public function discover(): array
    {
        $migrations = [];

        foreach ($this->migrationPaths as $path) {
            if (!\is_dir($path)) {
                continue;
            }

            $files = \scandir($path);
            if ($files === false) {
                continue;
            }

            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                if (\preg_match(self::MIGRATION_FILENAME_PATTERN, $file)) {
                    $name = \pathinfo($file, PATHINFO_FILENAME);
                    $fullPath = $path . '/' . $file;
                    $migrations[$name] = $fullPath;
                }
            }
        }

        \ksort($migrations);

        return $migrations;
    }

    /**
     * Get the list of already-applied migration names (this scope).
     *
     * @return string[] Applied migration names, ordered by execution
     */
    public function getApplied(): array
    {
        return \array_keys($this->getAppliedWithChecksum());
    }

    /**
     * Applied migrations of this scope as name => recorded sha256
     * ('' = recorded before M1, unverifiable). Duplicated names (should not
     * exist within one scope) collapse to the LAST recorded hash.
     *
     * Read-only: a missing ledger reads as [] and a failed read throws.
     *
     * @return array<string, string>
     */
    public function getAppliedWithChecksum(): array
    {
        $map = [];
        foreach ($this->ledgerReader()->rows() as $row) {
            $map[$row['migration']] = $row['checksum'];
        }

        return $map;
    }

    /**
     * Verify recorded checksums against the files on disk (M1).
     *
     * Programmatic surface for status tooling (M2 CLI --status consumes it);
     * migrate() enforces the same rule fail-loud before doing any work.
     * Pre-M1 rows (empty checksum) are skipped: unverifiable, never guessed.
     *
     * @return array<string, string> migration name => error ('' = clean);
     *                               empty array when everything verifies
     */
    public function verifyChecksums(): array
    {
        $errors = [];

        foreach ($this->getAppliedWithChecksum() as $name => $recorded) {
            if ($recorded === '') {
                continue; // legacy row: nothing trustworthy to compare against
            }

            $path = $this->findMigrationFile($name);

            if ($path === null) {
                $errors[$name] = "applied migration file is missing: {$name}";

                continue;
            }

            $actual = \hash_file('sha256', $path);

            if ($actual !== $recorded) {
                $errors[$name] = "checksum drift for {$name} (applied as {$recorded}, file now {$actual})";
            }
        }

        return $errors;
    }

    /**
     * Get pending (not yet applied) migrations.
     *
     * @return array<string, string> Map of migration name => file path for unapplied migrations
     */
    public function getPending(): array
    {
        $all = $this->discover();
        $applied = $this->getApplied();

        return \array_diff_key($all, \array_flip($applied));
    }

    /**
     * Read-only readiness check (dossier MODULE-LIFECYCLE.md L1): true when
     * every discovered migration of this scope is applied. Takes the M4
     * manifest fast path first — a manifest match proves nothing pending —
     * so the common steady-state answer costs one manifest read, not a
     * per-file comparison.
     *
     * Deliberately pending-only: checksum DRIFT is the migrate door's
     * fail-loud business (its `--status` deploy gate reports it); treating
     * drift as "not ready" would re-hash every applied file on every
     * request and silently merge two different failures into one answer.
     *
     * Read-only (RZ-G1 status): it runs per request without the runner lock,
     * so it never creates or alters a table; missing tables read as pending.
     */
    public function isUpToDate(): bool
    {
        $manifest = $this->manifestHash();

        if ($manifest !== null && $this->ledgerReader()->manifest() === $manifest) {
            return true;
        }

        return $this->getPending() === [];
    }

    /**
     * Run all pending migrations (this scope).
     *
     * Each call increments the batch number. All migrations in a single
     * migrate() call share the same batch, enabling batch-based rollback.
     *
     * Before any work, every checksummed applied file is re-verified (M1):
     * drift throws fail-loud — silently rewriting applied history is exactly
     * the incident this guards. $force is the operator-only escape hatch.
     *
     * @param bool $force Proceed despite checksum drift (operator decision;
     *                    never wire user input into this)
     *
     * @return string[] Names of migrations that were executed
     *
     * @throws DatabaseException If a migration file does not return a Migration instance,
     *                           or checksum verification fails while not forced
     * @throws Throwable If a migration's up() method throws
     */
    public function migrate(bool $force = false): array
    {
        return $this->withRunnerLock(function () use ($force): array {
            $this->ensureTrackingTable();

            // M4 fast path: a matching manifest proves nothing pending and no drift.
            // force never reads or writes the manifest.
            $manifest = $force ? null : $this->manifestHash();

            if ($manifest !== null && $this->manifestMatches($manifest)) {
                return [];
            }

            if (!$force) {
                $drift = $this->verifyChecksums();

                if ($drift !== []) {
                    $detail = \implode('; ', $drift);

                    throw new DatabaseException(
                        "Applied migrations drifted from their files (scope '{$this->scope}'): {$detail}. "
                        . 'Editing an applied migration rewrites shared history - restore the file, or '
                        . 'migrate(force: true) as an explicit operator decision.',
                    );
                }
            }

            $pending = $this->getPending();
            if (empty($pending)) {
                if ($manifest !== null) {
                    $this->storeManifest($manifest);
                }

                return [];
            }

            $batch = $this->getNextBatchNumber();
            $this->database->clearStatementPool();
            $executed = [];

            foreach ($pending as $name => $path) {
                $migration = $this->resolveMigration($path);
                $migration->up($this->schema);
                $this->recordMigration($name, $batch, (string) \hash_file('sha256', $path));
                $executed[] = $name;
            }

            if ($manifest !== null) {
                $this->storeManifest($manifest);
            }

            return $executed;
        });
    }

    /**
     * Rollback the last batch of migrations, or multiple batches (reverse order).
     *
     * @param int $steps Number of batches to rollback (default: 1)
     *
     * @return string[] Names of migrations that were rolled back
     *
     * @throws DatabaseException If the runner lock cannot be acquired or a migration file cannot be resolved
     * @throws Throwable If a migration's down() method throws
     */
    public function rollback(int $steps = 1): array
    {
        return $this->withRunnerLock(function () use ($steps): array {
            $this->ensureTrackingTable();
            $this->clearManifest();

            if ($steps < 1) {
                return [];
            }

            $quoted = $this->quotedTableName();
            $quotedScope = $this->database->getDBAdapter()->quote($this->scope);
            $query = $this->database->execute($this->database->prepare(
                "SELECT DISTINCT batch FROM {$quoted} WHERE scope = {$quotedScope} ORDER BY batch DESC",
            ));
            $batchesToRollback = \array_slice(\array_column($query->fetchAll(), 'batch'), 0, $steps);

            if (empty($batchesToRollback)) {
                return [];
            }

            $migrationsToRollback = [];
            foreach ($batchesToRollback as $batch) {
                $query = $this->database->execute($this->database->prepare(
                    "SELECT migration FROM {$quoted} WHERE batch = {$batch} AND scope = {$quotedScope} ORDER BY id DESC",
                ));
                foreach ($query->fetchAll() as $row) {
                    $migrationsToRollback[] = (string) $row['migration'];
                }
            }

            return $this->rollbackMigrations($migrationsToRollback);
        });
    }

    /**
     * Reset all migrations (rollback everything in reverse order).
     *
     * @return string[] Names of migrations that were rolled back
     *
     * @throws DatabaseException If the runner lock cannot be acquired or a migration file cannot be resolved
     * @throws Throwable If a migration's down() method throws
     */
    public function reset(): array
    {
        return $this->withRunnerLock(function (): array {
            $this->ensureTrackingTable();
            $this->clearManifest();

            $quoted = $this->quotedTableName();
            $quotedScope = $this->database->getDBAdapter()->quote($this->scope);
            $rows = $this->database->execute($this->database->prepare(
                "SELECT migration FROM {$quoted} WHERE scope = {$quotedScope} ORDER BY id DESC",
            ))->fetchAll();

            if (empty($rows)) {
                return [];
            }

            /** @var list<string> $names */
            $names = \array_map(static fn (array $r): string => (string) $r['migration'], $rows);

            return $this->rollbackMigrations($names);
        });
    }

    /**
     * Get the full migration status.
     *
     * Returns an array of status records, each containing:
     *   - name: Migration name
     *   - applied: Whether this migration has been applied
     *   - batch: Batch number (null if not applied)
     *   - executed_at: Execution timestamp (null if not applied)
     *   - checksum: Recorded sha256 ('' = pending, or applied pre-M1)
     *   - state: 'applied' or 'pending'
     *   - atomic: null (not known) for every row: this release writes NULL
     *     and claims no atomicity; a ledger without the column reads null too
     *
     * Reads are scoped to this manager's scope (M0). Read-only: no table is
     * created or altered, a missing ledger reads as every file pending, and a
     * failed read throws (never read as "missing").
     *
     * @return array<int, array{name: string, applied: bool, batch: int|null, executed_at: string|null, checksum: string, state: string, atomic: bool|null}>
     */
    public function getStatus(): array
    {
        $appliedMap = [];
        foreach ($this->ledgerReader()->rows() as $row) {
            $appliedMap[$row['migration']] = $row;
        }

        $status = [];

        // Every discovered file, then applied rows whose files are gone (orphaned)
        foreach ($this->discover() as $name => $path) {
            $status[] = $this->statusRow($name, $appliedMap[$name] ?? null);
            unset($appliedMap[$name]);
        }

        foreach ($appliedMap as $name => $record) {
            $status[] = $this->statusRow($name, $record);
        }

        return $status;
    }

    /**
     * Get the SchemaBuilder instance.
     *
     * @return SchemaBuilder
     */
    public function getSchemaBuilder(): SchemaBuilder
    {
        return $this->schema;
    }

    /**
     * Execute $fn while holding a driver-aware runner lock scoped to this
     * manager's tracking table and ownership scope.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function withRunnerLock(callable $fn): mixed
    {
        return MigrationLock::run(
            $this->database,
            $this->qualifiedTableName(),
            $this->scope,
            $this->lockTimeout,
            $fn,
        );
    }

    /**
     * @param list<string> $names
     *
     * @return string[]
     */
    private function rollbackMigrations(array $names): array
    {
        $this->database->clearStatementPool();
        $rolledBack = [];

        foreach ($names as $name) {
            $path = $this->findMigrationFile($name);

            if ($path !== null) {
                $migration = $this->resolveMigration($path);
                $migration->down($this->schema);
            }

            $this->removeMigrationRecord($name);
            $rolledBack[] = $name;
        }

        return $rolledBack;
    }

    /**
     * Physical column names of the tracking table, per driver catalog, for the
     * locked DDL path (SHOW COLUMNS throws on a missing table). PostgreSQL
     * uses the status reader's catalog read, which fails closed on a schema
     * the role may not use; an ALTER is issued only for a column it does not
     * list, because ALTER TABLE needs the owner even when it would do nothing.
     *
     * @return list<string>
     */
    private function trackingColumns(string $driverType, string $tableName): array
    {
        if ($driverType === 'pgsql') {
            $reader = $this->ledgerReader();

            return $reader->tableExists($tableName) ? $reader->ledgerColumns() : [];
        }

        $quoted = $this->quotedTableName();
        $sql = $driverType === 'mysql' || $driverType === 'mariadb' ? "SHOW COLUMNS FROM {$quoted}" : "PRAGMA table_info({$quoted})";

        $rows = $this->database->execute($this->database->prepare($sql))->fetchAll();

        return \array_values(\array_map(
            static fn (array $row): string => (string) ($driverType === 'mysql' || $driverType === 'mariadb' ? $row['Field'] : $row['name']),
            $rows,
        ));
    }

    /**
     * @param array{batch: int, executed_at: string|null, checksum: string}|null $record
     *
     * @return array{name: string, applied: bool, batch: int|null, executed_at: string|null, checksum: string, state: string, atomic: bool|null}
     */
    private function statusRow(string $name, ?array $record): array
    {
        return [
            'name' => $name,
            'applied' => $record !== null,
            'batch' => $record['batch'] ?? null,
            'executed_at' => $record['executed_at'] ?? null,
            'checksum' => $record['checksum'] ?? '',
            'state' => $record !== null ? 'applied' : 'pending',
            // Nothing in this release is claimed atomic; reading the ledger's
            // `atomic` value into this key is later work (proposal RZ-G1 §9).
            'atomic' => null,
        ];
    }

    private function ledgerReader(): MigrationLedgerReader
    {
        return new MigrationLedgerReader($this->database, $this->qualifiedTableName(), $this->qualifiedManifestName(), $this->scope);
    }

    /**
     * Self-heal older tables: CREATE IF NOT EXISTS is a no-op on an existing
     * table, so ADD a column the catalog does not list, and only then (once it
     * exists, no ALTER is sent, so only the first run needs the PostgreSQL
     * owner). PostgreSQL adds `atomic` with ADD COLUMN IF NOT EXISTS (a
     * concurrent add is a no-op); elsewhere an ALTER that fails is ignored only
     * when the catalog then shows the column (a concurrent add), else it is
     * rethrown. Runs under the runner lock (see ensureTrackingTable()).
     */
    private function healTrackingColumns(string $driverType, string $tableName): void
    {
        $existing = $this->trackingColumns($driverType, $tableName);
        $q = $this->quoteIdentifier($tableName);
        $columnDdl = [
            'scope' => "ALTER TABLE {$q} ADD COLUMN " . $this->quoteIdentifier('scope') . " VARCHAR(190) NOT NULL DEFAULT ''",
            'checksum' => "ALTER TABLE {$q} ADD COLUMN " . $this->quoteIdentifier('checksum') . " VARCHAR(64) NOT NULL DEFAULT ''",
            'atomic' => "ALTER TABLE {$q} ADD COLUMN " . ($driverType === 'pgsql' ? 'IF NOT EXISTS ' : '') . $this->quoteIdentifier('atomic') . ' SMALLINT NULL',
        ];

        foreach ($columnDdl as $column => $alter) {
            if (\in_array($column, $existing, true)) {
                continue;
            }

            try {
                $this->database->execute($this->database->prepare($alter));
            } catch (Throwable $e) {
                if ($driverType === 'pgsql' || !\in_array($column, $this->trackingColumns($driverType, $tableName), true)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Get the next batch number.
     */
    private function getNextBatchNumber(): int
    {
        $quoted = $this->quotedTableName();
        $row = $this->database->execute($this->database->prepare("SELECT MAX(batch) as max_batch FROM {$quoted}"))->fetch();

        return ($row && $row['max_batch'] !== null) ? ((int) $row['max_batch'] + 1) : 1;
    }

    /**
     * Record a migration as applied in the tracking table. `atomic` is
     * written as NULL (unknown): this release claims no atomicity.
     */
    private function recordMigration(string $name, int $batch, string $checksum = ''): void
    {
        $pdo = $this->database->getDBAdapter();
        $quoted = $this->quotedTableName();
        $sql = \sprintf(
            'INSERT INTO %s (migration, batch, scope, checksum, atomic) VALUES (%s, %d, %s, %s, NULL)',
            $quoted,
            $pdo->quote($name),
            $batch,
            $pdo->quote($this->scope),
            $pdo->quote($checksum),
        );
        $this->database->execute($this->database->prepare($sql));
    }

    /**
     * Remove a migration record from the tracking table (this scope only).
     */
    private function removeMigrationRecord(string $name): void
    {
        $pdo = $this->database->getDBAdapter();
        $sql = \sprintf(
            'DELETE FROM %s WHERE migration = %s AND scope = %s',
            $this->quotedTableName(),
            $pdo->quote($name),
            $pdo->quote($this->scope),
        );
        $this->database->execute($this->database->prepare($sql));
    }

    /**
     * Get the fully qualified tracking table name (with prefix).
     */
    private function qualifiedTableName(): string
    {
        return $this->database->getPrefix() . self::TRACKING_TABLE;
    }

    /**
     * Fast-path manifest hash covering discovered files (name + content sha256).
     */
    private function manifestHash(): ?string
    {
        $parts = [];

        foreach ($this->discover() as $name => $path) {
            $hash = \hash_file('sha256', $path);
            if ($hash === false) {
                return null;
            }
            $parts[] = $name . ':' . $hash;
        }

        return $parts === [] ? null : \hash('sha256', \implode("\n", $parts));
    }

    private function manifestMatches(string $manifest): bool
    {
        $sql = 'SELECT manifest FROM ' . $this->quotedManifestName()
            . ' WHERE scope = ' . $this->database->getDBAdapter()->quote($this->scope);
        $row = $this->database->execute($this->database->prepare($sql))->fetch();

        return \is_array($row) && ($row['manifest'] ?? '') === $manifest;
    }

    /**
     * Upsert the scope's manifest (driver-specific syntax).
     */
    private function storeManifest(string $manifest): void
    {
        $table = $this->quotedManifestName();
        $qScope = $this->database->getDBAdapter()->quote($this->scope);
        $qHash = $this->database->getDBAdapter()->quote($manifest);
        $driverType = $this->database->getDriverType() ?? 'sqlite';

        $sql = match ($driverType) {
            'mysql', 'mariadb' => "INSERT INTO {$table} (scope, manifest) VALUES ({$qScope}, {$qHash}) ON DUPLICATE KEY UPDATE manifest = VALUES(manifest)",
            'pgsql' => "INSERT INTO {$table} (\"scope\", \"manifest\") VALUES ({$qScope}, {$qHash}) ON CONFLICT (\"scope\") DO UPDATE SET \"manifest\" = EXCLUDED.\"manifest\"",
            default => "INSERT INTO {$table} (\"scope\", \"manifest\") VALUES ({$qScope}, {$qHash}) ON CONFLICT (\"scope\") DO UPDATE SET \"manifest\" = excluded.\"manifest\"",
        };

        $this->database->execute($this->database->prepare($sql));
    }

    private function clearManifest(): void
    {
        $sql = 'DELETE FROM ' . $this->quotedManifestName()
            . ' WHERE scope = ' . $this->database->getDBAdapter()->quote($this->scope);
        $this->database->execute($this->database->prepare($sql));
    }

    private function qualifiedManifestName(): string
    {
        return $this->database->getPrefix() . self::MANIFEST_TABLE;
    }

    private function quotedManifestName(): string
    {
        return $this->quoteIdentifier($this->qualifiedManifestName());
    }

    private function quotedTableName(): string
    {
        return $this->quoteIdentifier($this->qualifiedTableName());
    }

    private function quoteIdentifier(string $name): string
    {
        $driver = $this->database->getDriverType() ?? 'sqlite';

        return ($driver === 'mysql' || $driver === 'mariadb') ? "`{$name}`" : '"' . $name . '"';
    }

    /**
     * Resolve a migration file to a Migration instance.
     *
     * The file must return a Migration instance (typically via anonymous class).
     *
     * @param string $path Absolute path to the migration file
     *
     * @return Migration
     *
     * @throws DatabaseException If the file does not return a Migration instance
     */
    private function resolveMigration(string $path): Migration
    {
        if (!\file_exists($path)) {
            throw new DatabaseException("Migration file not found: {$path}");
        }

        $result = require $path;

        if (!$result instanceof Migration) {
            throw new DatabaseException(
                "Migration file must return a Migration instance: {$path}",
            );
        }

        return $result;
    }

    /**
     * Find the file path for a migration by name.
     *
     * Searches all registered paths for a matching migration file.
     *
     * @param string $name Migration name (without .php extension)
     *
     * @return string|null Absolute file path, or null if not found
     */
    private function findMigrationFile(string $name): ?string
    {
        $all = $this->discover();

        return $all[$name] ?? null;
    }
}
