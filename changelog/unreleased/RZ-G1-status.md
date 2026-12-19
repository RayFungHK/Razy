# RZ-G1 (status): read-only migration status, `state` and `atomic` keys, `--check`

**Behaviour change in status, none in applying migrations.** `getStatus()`, `verifyChecksums()`,
`getApplied()`, `getPending()`, `isUpToDate()` and `migrate --status` no longer create or alter tables, on every
driver. On a database where the migration tables do not exist yet, status reads every file as pending and the first
`migrate` run creates them. `getStatus()` rows gain `state` (`applied` or `pending`) and `atomic` (`null`: not known,
also for every row this release writes). The ledger gains a nullable `atomic` column, which the next `migrate` run adds
under the runner lock. Status reads a ledger that does not have it yet without altering it, and does the same for an
older ledger without the `scope` or `checksum` column (pre-M0 rows still read as scope `''`). A status read that fails
(permission, connection, query error, including the catalog read) reports `[FAIL]` and exits 1. It is never read as a
missing table or column. `migrate --status` takes `--check` (exit 2 when files are pending and nothing exits 1) and no
longer prints `[OK] Migration pass complete.`. As before, it exits 1 for checksum drift and when a module's
configuration cannot be read.

This release does **not** change how migration files are applied or rolled back and makes no atomicity claim.

## Compatibility

- Plain `--status` with pending files still exits 0.
- Exit 1 for checksum drift and for a module whose database config cannot be read or connected is **existing
  behaviour**, unchanged. Exit 1 for a status read that fails after connecting is **new and explicit**. Before, that
  path was an uncaught throw whose exit code was never determined.
- `--check` is only valid together with `--status`. Without it, the command exits 1 with an error and applies nothing.
- Code that relied on a status call creating or upgrading the tracking tables (including `isUpToDate()` on a fresh
  database) must run `migrate` first. `isUpToDate()` returns the same answers as before.
- Code that reads status rows by key is unaffected: the existing keys are unchanged and the two new keys are additive.
- `ensureTrackingTable()` stays public. Inside the manager only the locked `migrate()`, `rollback()` and `reset()`
  call it. A direct call still runs DDL without the lock, as before.

## Details

- New `Razy\Database\MigrationLedgerReader`: catalog-first, SELECT-only reads. PostgreSQL uses `to_regclass()` and
  `pg_catalog.pg_attribute`, which resolve the same relation as the ledger query and are not filtered by privileges,
  so a role without privilege on the ledger fails on the ledger query, never as "missing". MySQL and MariaDB use
  `information_schema` limited to `DATABASE()`. SQLite and custom driver types use `sqlite_master` and
  `pragma_table_info`.
- **Not verified:** nothing ran on MySQL or MariaDB. Known residual there: `information_schema` hides a table the role
  has no privilege on at all, so such a role reads the ledger as absent (every file pending) instead of failing.
- New `Razy\Database\MigrationStatusExit::code()` holds the exit-code rule (1 beats 2, 2 only with `--check`).
