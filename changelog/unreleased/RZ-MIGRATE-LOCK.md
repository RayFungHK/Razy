# RZ-MIGRATE-LOCK: driver-aware runner locking in `MigrationManager`

**Added (backward-compatible).** Concurrent `migrate()`, `rollback()`, and `reset()` runners that share the same `(database, tracking table, scope)` lock key run serially. Different scopes acquire separate locks, including when they share a legacy tracking table.

## Added

- `Razy\Database\MigrationManager::DEFAULT_LOCK_TIMEOUT` is 30 seconds. Set the wait with the optional constructor argument `$lockTimeout` or `setLockTimeout(int $seconds)`, and read it with `getLockTimeout()`. Negative values throw `InvalidArgumentException`.
- The runner holds the lock through tracking-table setup, checksum verification, discovery, execution, and manifest updates. It refuses to start inside a caller-owned transaction. Release runs even if the migration throws. A failed release after a successful migration raises `DatabaseException`, and a migration exception takes precedence if both operations fail.
- PostgreSQL uses a signed 32-bit key pair with `pg_try_advisory_lock` and `pg_advisory_unlock`. MySQL and MariaDB include the selected database name in their `GET_LOCK` and `RELEASE_LOCK` key. The runner can reconnect once if the initial lock statement loses the connection and suppresses reconnects while the session lock is held.
- File-backed SQLite uses a fixed-length sibling lock file and `flock()`. Plain in-memory databases have per-connection locks. Named shared-cache memory URIs share an in-process lock.
- The CLI accepts `--lock-timeout=<seconds>` on `php Razy.phar migrate`. Use `0` to try once without waiting. `--status` skips the runner lock and may initialize or upgrade migration metadata.
