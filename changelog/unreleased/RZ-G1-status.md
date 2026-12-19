# RZ-G1 (status): read-only migration status, `state` and `atomic` keys, `--check`

**Behaviour change in status, none in applying migrations.** `getStatus()`, `verifyChecksums()`,
`getApplied()`, `getPending()`, `isUpToDate()` and `migrate --status` no longer create or alter tables, on every
driver. On a database where the migration tables do not exist yet, status reads every file as pending and the first
`migrate` run creates them (one PostgreSQL exception, a same-named ledger the role may not use: see Compatibility). `getStatus()` rows gain `state` (`applied` or `pending`) and `atomic` (`null`: not known,
for every row, also for a row whose column holds a value). The ledger gains a nullable `atomic` column, which the next
`migrate` run adds under the runner lock. Status reads a ledger that does not have it yet without altering it, and
does the same for an older ledger without the `scope` or `checksum` column (pre-M0 rows still read as scope `''`).

A status read that fails (permission, connection, query error, including the catalog read) throws; `migrate --status`
reports it as `[FAIL]` and exits 1. It is never read as a missing table or column. One method answers without reading
the ledger rows: `isUpToDate()` returns `true` when the stored manifest can be read and matches the files, as before;
when it cannot read the manifest, or it does not match, it reads the ledger and a failure throws.

`migrate --status` takes `--check` (exit 2 when files are pending and nothing exits 1) and no longer prints
`[OK] Migration pass complete.`. As before, it exits 1 for checksum drift and when a module's configuration cannot be
read. `--check` requires `--status`: without it the command exits 1 before the distributor loads or any database is
connected, so nothing is written (no table, no DDL, no row) and no migration file runs.

This release does **not** change how migration files are applied or rolled back and makes no atomicity claim.

## Compatibility

- **PostgreSQL upgrade: run the first locked run after this release (`migrate`, or `rollback` if that comes first) as a
  role that owns the ledger table.** That run adds the `atomic` column (`ALTER TABLE razy_migrations ADD COLUMN IF NOT EXISTS atomic ...`), and PostgreSQL allows
  `ALTER TABLE` only to the table's owner. A role with schema `CREATE` and ledger DML but not ownership fails with
  `must be owner of table razy_migrations` under the runner lock, before any migration file runs, so nothing is
  half-applied. A non-owner's first `rollback` fails the same way, before any `down()` runs (measured on PostgreSQL
  16). Do it once: run that first `migrate` as the owner. Ownership is needed for that run only: once the column
  exists, `migrate` and `rollback` read the catalog and send no `ALTER TABLE`, so the same non-owner role then migrates
  and rolls back as before. SQLite has no owners. On MySQL and MariaDB the same run needs the `ALTER` privilege on the table (by
  reading the documentation; not run).
- **PostgreSQL, shared `search_path`: status fails until the role's first `migrate`.** Status cannot tell a privilege
  mistake from another role's ledger. Take a role whose `search_path` reaches a same-named ledger in a schema it may
  not use (no `USAGE`), and which has no ledger of its own yet. For that role every status path fails (`--status` and
  `--status --check` exit 1, `isUpToDate()` throws) instead of reading every file as pending. A deploy step that waits
  for `--status --check` to return 2 before it runs `migrate` stops there. The way out: run `migrate` (it creates the
  role's own ledger, which then resolves and is read normally), or take the other schema off that role's
  `search_path`.
- PostgreSQL `search_path` is split by the server's rules, as measured on PostgreSQL 16:
  - quoted names, including a comma or `""` inside one;
  - unquoted names lower-cased in A-Z only, then compared with `$user`, so an unquoted `$USER` is the current role too;
  - `$user` is `current_user`;
  - whitespace is space, tab, newline, carriage return and form feed, not vertical tab;
  - an empty quoted name `""` names no schema. `SET search_path TO ''` stores it, and status then reads the ledger as
    absent, as the server resolves it.

  A value that cannot be split reliably is a read failure, never a missing ledger. That covers a name over 63 bytes,
  and an unquoted non-ASCII name either in a single-byte server encoding (the server lower-cases by its locale) or
  with a client encoding such as SJIS, BIG5 or GBK.
- Plain `--status` with pending files still exits 0.
- Exit 1 for checksum drift and for a module whose database config cannot be read or connected is **existing
  behaviour**, unchanged. Exit 1 for a status read that fails after connecting is **new and explicit**. Before, that
  path was an uncaught throw whose exit code was never determined.
- `--check` without `--status` exits 1 with an error and writes nothing (see above).
- Code that relied on a status call creating or upgrading the tracking tables (including `isUpToDate()` on a fresh
  database) must run `migrate` first. `isUpToDate()` returns the same answers as before.
- Code that reads status rows by key is unaffected: the existing keys are unchanged and the two new keys are additive.
- `ensureTrackingTable()` stays public. Inside the manager only the locked `migrate()`, `rollback()` and `reset()`
  call it. A direct call still runs DDL without the lock, as before.

## Details

- New `Razy\Database\MigrationLedgerReader`: catalog-first, SELECT-only reads.
  - PostgreSQL uses `to_regclass()` and `pg_catalog.pg_attribute`. They resolve the same relation as the ledger query
    and are not filtered by table privileges, so a role without privilege on the ledger fails on the ledger query,
    never as "missing". `to_regclass()` does answer NULL when the role has no `USAGE` on the table's schema. The
    reader therefore also looks in `pg_class` for the table in a `search_path` schema the role may not use, and
    reports that as a read failure, never as an absent ledger.
  - MySQL and MariaDB use `information_schema` limited to `DATABASE()`.
  - SQLite and custom driver types use `sqlite_master` and `pragma_table_info`.
- **Not verified:** nothing ran on MySQL or MariaDB. Two known residuals, found by reading the code:
  - `information_schema` hides a table the role has no privilege on at all. Such a role reads the ledger as absent
    (every file pending) instead of failing.
  - With no default database selected, `DATABASE()` is NULL. The ledger then also reads as absent, where the old
    `SELECT` failed.
- New `Razy\Database\MigrationStatusExit::code()` holds the exit-code rule (1 beats 2, 2 only with `--check`).
