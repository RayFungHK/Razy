# RZ-MIGRATE-LOCK: driver-aware runner locking in `MigrationManager`

**Added (backward-compatible).** Concurrent `migrate()`, `rollback()`, and `reset()` runs targeting the same tracking table and ownership scope are now serialized behind a driver-aware runner lock, preventing duplicate schema execution and tracking-table races across deploys or worker startups.

## Added
- `Razy\Database\MigrationManager::DEFAULT_LOCK_TIMEOUT` (`30` seconds), optional constructor parameter `int $lockTimeout = self::DEFAULT_LOCK_TIMEOUT`, `setLockTimeout(int $seconds): static` (throws `\InvalidArgumentException` on negative values), and `getLockTimeout(): int`.
- `Razy\Database\MigrationLock` helper used by `MigrationManager::withRunnerLock()` to wrap the full execution of `migrate()`, `rollback()`, and `reset()` (including tracking-table setup, checksum verification, discovery, execution, and manifest updates) and always release in `finally` without masking exceptions thrown by a migration:
  - **PostgreSQL (`pgsql`):** deterministic signed 32-bit key pair derived from `sha256("razy:migration-lock:{$tableName}:{$scope}")`, acquired via a bounded `SELECT pg_try_advisory_lock(?, ?)` polling loop (never mutating session `lock_timeout`) and released with `SELECT pg_advisory_unlock(?, ?)`.
  - **MySQL / MariaDB (`mysql`, `mariadb`):** deterministic ASCII key `'razy_mig_' . substr(hash('sha256', "{$tableName}:{$scope}"), 0, 48)`, acquired with `SELECT GET_LOCK(?, ?)` (requiring strict `(int) $val === 1`) and released with `SELECT RELEASE_LOCK(?)`.
  - **SQLite (`sqlite`):** non-blocking `flock(LOCK_EX | LOCK_NB)` polling loop on a deterministic sibling lock file (`<dbPath>.<hash>.razy-migrate.lock`) for file-backed databases, or an in-process static lock map keyed by `spl_object_id($pdo) . ':' . $tableName . ':' . $scope` for `:memory:` / `mode=memory` databases.
- CLI option `--lock-timeout=<seconds>` on `php Razy.phar migrate` (`src/system/terminal/migrate.inc.php`), validated as a non-negative integer and forwarded to write paths (`migrate`, `--rollback`); `--status` remains read-only and does not acquire the write lock.
