# Proposal RZ-G1: atomic migration files

Status: **proposal, nothing implemented.** Code state described below is `master` at `f9a5319`
(RZ-MIGRATE-LOCK). Evidence: [`tests/MigrationAtomicityTest.php`](../../tests/MigrationAtomicityTest.php) and
[`tests/repro/migration-status-exit.sh`](../../tests/repro/migration-status-exit.sh).

## 1. The gap

`MigrationManager::migrate()` runs a pending file as two separate steps, `up()` and then `recordMigration()`
(`MigrationManager.php:485-490`). `rollbackMigrations()` does the same for `down()` and `removeMigrationRecord()`
(`:675-693`). Nothing wraps either pair in a transaction, so on PostgreSQL, which has transactional DDL, a failure
between or inside the steps leaves partial work behind:

| Failure | What is left today (measured on PostgreSQL 16) |
|---|---|
| second statement of `up()` fails | the first statement is committed, no ledger row, the file reports `pending` |
| the ledger `INSERT` fails | all of `up()` is committed, no ledger row |
| second statement of `down()` fails | the first `down()` statement is committed, the ledger row still says applied |
| the ledger `DELETE` fails | all of `down()` is committed, the row still says applied |

The retry of a half-applied `up()` stops on its own leftover (`42P07 relation already exists`) and needs manual
cleanup. `migrate <dist> --status` cannot tell this state from "never run": it prints `pending`, summary
`applied=0 pending=1 drift=0`, and exits 0 (`migrate.inc.php:192-234` returns only `$drift !== []`). It also prints
`[OK] Migration pass complete.` at the end of a status run.

`SchemaBuilder::run()` already applies a multi-statement builder call all-or-nothing on PostgreSQL
(`SchemaBuilder.php:178-196`), so the framework treats transactional DDL as a feature elsewhere. The manager does
not extend that guarantee to the file, which is the unit authors write, review and record.

## 2. Contract (normative)

On a driver with transactional DDL (PostgreSQL; see §5 for the others):

1. **One file, one transaction.** `up()` and the insert of its ledger row commit together or not at all. `down()`
   and the delete of its ledger row likewise. The unit is the file, not the batch: files that finished before a
   failing file stay applied and recorded, as today.
2. **A failure leaves nothing.** After any error in `up()`, in the ledger write or in `COMMIT`, the database holds
   no effect of that file and no ledger row, and the file is plainly `pending`. The retry needs no cleanup.
3. **The ledger is the truth.** Row present means the file's effects are committed; row absent means none are. This
   also settles an unknown `COMMIT` outcome (connection lost mid-commit): the next run reads the ledger. The
   manager never retries a transaction itself (RZ-DB-RETRY already forbids it).
4. **Never silently degraded.** A file that cannot run in a transaction is identified (§4), runs outside one, and the
   fact is recorded in the ledger and shown in `getStatus()` and the CLI. A driver without transactional DDL says so
   (§5). There is no path where a file quietly runs non-atomically.
5. **No success exit for a state that needs attention.** `migrate --status` exits non-zero for a half-applied file
   and for drift, and offers a gate for pending files (§7).
6. **Locking is unchanged in kind.** The transaction starts after the runner lock is acquired and ends before it is
   released (§6).

## 3. Failure behaviour

| Event | Behaviour |
|---|---|
| a statement of `up()` throws | `ROLLBACK`; exception propagates (CLI: `[FAIL]`, exit 1); ledger untouched; file stays pending |
| ledger `INSERT` throws | same rollback; the file's effects are gone with it |
| `COMMIT` throws | server rolled back, or the link died: outcome read from the ledger on the next run (contract 3) |
| `down()` or ledger `DELETE` throws | `ROLLBACK`; the file stays applied and recorded; later files in the same rollback are not attempted |
| retry | re-run `migrate`; a fixed file applies from a clean state. Edited-after-failure files have no checksum yet, so no drift error |
| rollback of several files | one transaction per file, reverse order; a failure stops the pass with earlier files undone and recorded as removed |
| a file whose `up()` catches a failed statement and continues | on PostgreSQL the transaction is aborted after the failed statement (`25P02`). Wrap the statement in `Database::transaction()`, which nests as a savepoint |
| manifest fast path (M4) | untouched: stored after the loop, cleared by `rollback()`/`reset()` |

A migration that runs a long backfill now holds its locks until the file commits. Split a backfill into its own
file, or declare it non-transactional and batch it.

## 4. Non-transactional operations

PostgreSQL refuses these inside a transaction block with SQLSTATE `25001`: `CREATE INDEX CONCURRENTLY`,
`REINDEX ... CONCURRENTLY`, `DROP INDEX CONCURRENTLY`, `VACUUM`, `CREATE`/`DROP DATABASE`, `CREATE`/`DROP TABLESPACE`,
`ALTER SYSTEM`, `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY`. `ALTER TYPE ... ADD VALUE` is allowed in a
transaction since PostgreSQL 12, but the new value cannot be used until commit (`55P04`), so a file that adds an
enum value and uses it must be split. Session state set outside `SET LOCAL` (`pg_advisory_lock`, a plain `SET` that
commits) is not undone by `ROLLBACK`.

Identification, strongest first:

1. **Declared.** `Migration::isTransactional(): bool`, default `true`. A file that must run outside a transaction
   overrides it to `false`. One concern per file: a declared file should hold the non-transactional statement and
   little else.
2. **Enforced by the server.** An undeclared file that issues such a statement fails with `25001` inside the
   transaction; the whole file rolls back; the manager rethrows it as a `DatabaseException` naming the file and the
   remedy ("declare `isTransactional(): false`"). Nothing is recorded, so an upgrade fails loud and early.
3. **Advisory lint (follow-up, warning only).** A static scan of `SchemaBuilder::raw()` literals for the tokens
   above can warn at `--status` time. It cannot see dynamic SQL, so it never replaces 1 and 2.

A declared file runs outside a transaction with a visible protocol:

1. insert its ledger row with `state = running`, `atomic = 0` (committed on its own);
2. run `up()`;
3. set `state = applied`.

A crash or error between 2 and 3 leaves a `running` row. `getStatus()` reports it as `half_applied`, `--status` prints
it and exits 1, and `migrate()` refuses to start for that scope (`half-applied file(s): <names>`) until an operator
resolves it. Resolution verbs (`--mark-applied=<file>`, `--discard=<file>`, explicit module, under the runner lock)
are specified here and land in a follow-up PR (§8, PR 4).

## 5. Drivers

| Driver | `Driver::supportsTransactionalDdl()` | Behaviour |
|---|---|---|
| PostgreSQL | `true` | contract §2 applies |
| MySQL / MariaDB | `false` | DDL commits implicitly, so a wrapper cannot roll it back and a `BEGIN` would end silently at the first `CREATE`. **Documented non-atomic.** No wrapper. The CLI prints `[non-atomic driver]` per module, a failure message states the file may be partly applied, and rows record `atomic = 0` |
| SQLite | `false` (phase 1) | SQLite does support transactional DDL, so this is a conservative choice, not a limit: it keeps the embedded/test driver on today's behaviour for phase 1. Phase 2 may flip the capability. Rows record `atomic = 0` |
| custom `Driver` subclass | `false` by default | opt in by overriding; unchanged until then |

On a non-atomic driver a file may still declare `isTransactional(): false` to get the `running` marker protocol; an
undeclared file keeps today's retry behaviour (a failure that changed nothing can simply be re-run), but is never
presented as atomic.

Note for the ruling: it describes MySQL and SQLite together as "DDL auto-commit". That is true of MySQL and
MariaDB. SQLite is the exception, and the capability flag keeps it a one-line change later.

## 6. Locks and nesting

**Runner lock (RZ-MIGRATE-LOCK).** `MigrationLock::run()` refuses to start inside a caller transaction
(`requireAvailableAdapter`), acquires a session-level advisory lock, runs the manager's closure, then rolls back any
transaction still open and releases the lock (`runLocked`). The file transaction opens and closes inside that
closure, so the lock outlives every commit and rollback and is never held by a transaction. `runLocked`'s
rollback-before-unlock stays as a backstop and should not fire on the atomic path. `pg_advisory_xact_lock()` inside
`up()` is fine; a session-level `pg_advisory_lock()` is not undone by `ROLLBACK` (§4).

**The file's own transaction.**

| What `up()` does | Result |
|---|---|
| nothing special | runs inside the manager's transaction |
| `Database::beginTransaction()` / `commit()` / `rollback()`, or `Database::transaction()` | nests as a savepoint (`Transaction` already does this); rolled back with the file |
| `PDO::beginTransaction()` directly | **refused**: `DatabaseException` "opened its own transaction", before the file's work is committed or recorded |
| raw `COMMIT`, `ROLLBACK` or `BEGIN` through `raw()` | detected right after `up()` and **before** the ledger write (`PDO::inTransaction()` is false); the file is not recorded and the error names it. Statements before the `COMMIT` are already committed and cannot be undone: residual risk R1 |

## 7. Status and exit codes

`getStatus()` rows gain two keys (existing keys unchanged):

| Key | Values |
|---|---|
| `state` | `applied`, `pending`, `half_applied`, plus today's drift shown by `verifyChecksums()` |
| `atomic` | `true`, `false`, or `null` (pending, or a row written before this change) |

`migrate <dist> --status` exit codes:

| Exit | Meaning |
|---|---|
| 0 | every discovered file applied, no drift, nothing half-applied |
| 1 | drift (today), a half-applied file (new), or any failure |
| 2 | pending files, **only with the new `--check` flag** |

`--status` also stops printing `[OK] Migration pass complete.` for a read-only run.

**Decision for the Chief:** the ruling says status must not exit 0 for a pending file. Once §2 holds on PostgreSQL,
"first statement committed, file shown as pending" can no longer happen, so plain `pending` is again an honest
"not yet run" and many deploy gates read it exactly that way before `migrate`. Recommended: half-applied and drift
exit 1 immediately; pending exits 2 under `--check` in the first release and becomes the default for `--status` two
releases later, with a notice from the first. Option A (flip pending to non-zero at once) is a one-line change but
breaks every pipeline that runs `--status` informationally.

## 8. Rollout, deprecation, CHANGELOG

| Release | Behaviour |
|---|---|
| N | Atomic by default on PostgreSQL. `isTransactional()` permanent. Escape hatch for the transition: `--no-atomic` / `MigrationManager::setAtomic(false)`, loud (deprecation notice every run), recorded as `atomic = 0`. `--check` added. Raw `PDO::beginTransaction()` in a migration refused |
| N+1 | Escape hatch warns as deprecated; `--status` prints the pending exit-code notice |
| N+2 | Escape hatch removed (per-file declaration remains); `--status` exits 2 on pending |

Pull requests, each small and reviewed on its own:

1. Ledger columns `atomic`, `state`; `getStatus()` keys; CLI status exit 1 on half-applied (no behaviour change for
   existing files).
2. `Driver::supportsTransactionalDdl()`, `Migration::isTransactional()`, `applyFile()` / `inFileTransaction()` on
   PostgreSQL, the contract tests unskipped, characterisation tests deleted.
3. `rollbackMigrations()` atomic; the `25001` mapping; `--no-atomic`; `--check`.
4. Resolution verbs for half-applied files; the advisory lint.

Draft `changelog/unreleased/RZ-G1.md` entry (written with PR 2, not before, so the changelog never announces
unshipped behaviour):

> **RZ-G1** — **Data integrity, behaviour change, check before you upgrade:** on PostgreSQL a migration file's
> `up()` and its ledger row now commit in one transaction, and so do `down()` and the removal of its row. Before, a
> failing statement left the earlier statements committed with no ledger row, the file showed as pending, and the
> retry stopped on the leftover. **A migration that issues `CREATE INDEX CONCURRENTLY`, `VACUUM` or another statement
> PostgreSQL refuses inside a transaction must declare `public function isTransactional(): bool { return false; }`.**
> **A migration that opens its own transaction with `PDO::beginTransaction()` is refused; use
> `Database::beginTransaction()` or `Database::transaction()`, which nest as savepoints.** `getStatus()` rows gain
> `state` and `atomic`; `migrate --status` exits 1 for a half-applied file and takes `--check` (exit 2 on pending).
> MySQL, MariaDB and SQLite keep running non-atomically; the CLI says so.

## 9. Implementation sketch (not the implementation)

All names are in `src/library/Razy/Database/MigrationManager.php` unless noted; line numbers are `f9a5319`.

| Function | Change |
|---|---|
| `migrate()` `:445` | before the loop call `refuseHalfApplied()`; in the loop replace `up()` + `recordMigration()` with `applyFile($name, $batch, $path, $migration)` |
| `applyFile()` *(new)* | pick the path: `supportsTransactionalDdl() && isTransactional()` → `inFileTransaction()` around `up()`, `assertStillInTransaction()`, `recordMigration()`; declared non-transactional → `running` row, `up()`, set `applied` |
| `inFileTransaction()` *(new)* | `Database::beginTransaction()` (so savepoints and `SchemaBuilder::run()`'s `inTransaction()` check keep working), run, assert, `commit()`; on `Throwable`, roll back if `PDO::inTransaction()` and rethrow; map `PDOException` "already an active transaction" and `25001` to the named refusals; `clearStatementPool()` after a rollback |
| `assertStillInTransaction()` *(new)* | after `up()`, before the ledger write: if `PDO::inTransaction()` is false, reset the `Transaction` level (`resetAfterPdoRollback`) and throw |
| `rollbackMigrations()` `:675` | wrap each `down()` + `removeMigrationRecord()` in `inFileTransaction()`; a file missing on disk keeps today's behaviour (row removed only) |
| `recordMigration()` `:733` | take `atomic` and `state`; `removeMigrationRecord()` `:751` unchanged |
| `ensureTrackingTable()` `:185` | self-heal `atomic SMALLINT NULL` and `state VARCHAR(16) NOT NULL DEFAULT 'applied'` for every driver, with `ADD COLUMN IF NOT EXISTS` on PostgreSQL (see R5) |
| `getAppliedWithChecksum()` `:330` | filter `state = 'applied'`, so `getApplied()`, `getPending()` and `verifyChecksums()` ignore `running` rows |
| `getStatus()` `:590` | add `state` and `atomic` |
| `Migration.php` | `isTransactional(): bool` returning `true` |
| `Driver.php` | `supportsTransactionalDdl(): bool` returning `false`; `Driver/PostgreSQL.php` overrides to `true` |
| `MigrationLock.php` | no change |
| `src/system/terminal/migrate.inc.php` `:192` | `$renderStatus` returns drift, half-applied and pending counts; exit codes §7; `--check`, `--no-atomic`; `[non-atomic driver]` line; drop the `[OK]` line in status mode |

### Prototype evidence

A throwaway patch (not committed, about 120 changed lines in `MigrationManager.php` and `Migration.php`) was written
against `f9a5319` to check that the contract is satisfiable and to find the risks:

- `MigrationAtomicityTest` with `RAZY_RZ_G1_CONTRACT=1`: all 12 contract tests pass; the characterisation tests for
  PostgreSQL fail, as designed (they are deleted by the implementation PR).
- The existing migration suites (`MigrationLockTest`, `MigrationTest`, `MigrationGovernanceTest`,
  `MigrateCommandTest`, 142 tests, live PostgreSQL 16): 141 pass, 1 expected conflict.
  `testPostgresMigrationRollsBackOpenTransactionBeforeUnlock` with a file that leaves a raw
  `PDO::beginTransaction()` open expects "left a database transaction open"; the new behaviour refuses it earlier
  with "opened its own transaction". The implementation PR updates that expectation.

### Risks

| # | Risk | Mitigation |
|---|---|---|
| R1 | A raw `COMMIT`/`ROLLBACK` inside `up()` ends the manager's transaction; what ran before it cannot be undone. Found by the prototype: checking after the ledger write recorded the file in autocommit | check between `up()` and the ledger write (done in the prototype); the error is the only report, status shows `pending`. A later refinement could write a `running` row at that point |
| R2 | Authors whose files catch a failed statement and carry on | PostgreSQL aborts the transaction (`25P02`); document the savepoint pattern (§3) |
| R3 | Lock duration: a long file holds its locks to commit | document; split backfills; consider `SET LOCAL lock_timeout` per file later |
| R4 | Statement pool and plan cache after a rolled-back DDL | `clearStatementPool()` after a rollback, as `migrate()` already does before the loop |
| R5 | `--status` calls `ensureTrackingTable()` without the runner lock, so two processes can both add the new columns | `ADD COLUMN IF NOT EXISTS` on PostgreSQL; tolerate "duplicate column" on the others |
| R6 | Legacy ledger rows: they were written non-atomically and cannot be classified | `atomic` is `NULL`, shown as unknown, never as atomic |
| R7 | Existing third-party files with `CONCURRENTLY` or `VACUUM` start failing after the upgrade | the `25001` mapping names the file and the fix; nothing is recorded; changelog says check before upgrading; the lint is a follow-up |
| R8 | The old behaviour for a migration author who relied on "partial progress survives a failure" (for example resumable backfills) | declare `isTransactional(): false`; the `running` protocol makes the resume explicit |
| R9 | `Database` and `Transaction` track the nesting level themselves | always go through `Database::beginTransaction()`; reset with `resetAfterPdoRollback` if PDO's state diverges |

## 10. Open decisions

1. `--status` and pending files: staged (recommended) or immediate (§7).
2. SQLite in phase 1: non-atomic, as the ruling states, or atomic from the start (§5).
3. The transitional `--no-atomic` escape hatch: accept it for two releases, or ship with no global hatch and only
   per-file declaration.
4. Whether R1's `running` row on a detected raw `COMMIT` belongs in PR 2 or later.

## 11. Out of scope

Choosing between migration histories, refusing a foreign history in the same database, and anything about a specific
application. This proposal changes how one file is applied and recorded, nothing about which files are chosen.
