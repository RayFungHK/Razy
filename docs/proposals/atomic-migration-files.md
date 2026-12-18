# Proposal RZ-G1: atomic migration files

Status: **proposal, nothing implemented.** Code state described below is `master` at `f9a5319`
(RZ-MIGRATE-LOCK). Evidence: [`tests/MigrationAtomicityTest.php`](../../tests/MigrationAtomicityTest.php) and
[`tests/repro/migration-status-exit.sh`](../../tests/repro/migration-status-exit.sh). Both run only in a database they
create and drop themselves (§10).

Revision 2 (fix round). Changes against revision 1: staged exit codes (§7); SQLite and MySQL/MariaDB wording (§5);
no global switch to turn atomicity off, only a per-file declaration that is recorded before the file runs (§4, §8);
a crash-safe intent record and a manual-review state for transaction boundaries that cannot be refused beforehand (§4);
the promise in §2 narrowed to what a definite rollback can undo; `--status` strictly read-only, every state transition
under the runner lock (§6).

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

Two more facts about today's status path matter for the design. `getStatus()`, `verifyChecksums()` and `getApplied()`
all call `ensureTrackingTable()`, which creates and alters tables, **without** the runner lock, so a "read-only"
`--status` can run DDL concurrently with a migrator (reproduced by `testContractStatusNeverModifiesTheDatabase`). And
the manager has no record of intent: when a run dies, nothing on disk says which file was in flight.

`SchemaBuilder::run()` already applies a multi-statement builder call all-or-nothing on PostgreSQL
(`SchemaBuilder.php:178-196`), so the framework treats transactional DDL as a feature elsewhere. The manager does
not extend that guarantee to the file, which is the unit authors write, review and record.

## 2. Contract (normative)

On a driver with transactional DDL (PostgreSQL; see §5 for the others):

1. **One file, one transaction.** `up()` and the insert of its ledger row commit together or not at all. `down()`
   and the delete of its ledger row likewise. The unit is the file, not the batch: files that finished before a
   failing file stay applied and recorded, as today.
2. **A definite rollback leaves nothing in the database that the transaction wrote.** After an error in `up()`, in
   the ledger write or in `COMMIT` that the server answered with a rollback, the file's rows, tables and ledger row
   are gone and the file is plainly `pending`. **Only effects inside a transaction that definitely rolled back are
   promised undone.** Not promised, and not claimed anywhere in this proposal:
   - sequence values consumed by `nextval()` / `setval()` (a rolled-back transaction leaves a gap);
   - session-level state: `pg_advisory_lock()`, `SET` outside `SET LOCAL` that was committed, prepared statements;
   - effects outside the transaction: other connections, `dblink` or foreign-table writes, files, HTTP, caches,
     anything the PHP code of `up()` does that is not a statement on the manager's connection;
   - anything a file commits itself (a runaway boundary, §4.1) and anything a file declares non-transactional.
3. **The ledger and the intent record are the truth, never a guess.** After a crash, a lost connection or an unknown
   `COMMIT` outcome the next run decides from the database (§4.4), under the runner lock. The manager never retries
   a transaction itself (RZ-DB-RETRY already forbids it).
4. **Never silently degraded.** A file that cannot run in a transaction runs outside one only because the file says
   so, and a recoverable record exists **before** it runs (§4.3). There is no global switch, no manager setter and no
   CLI flag that turns atomicity off. A driver without verified transactional DDL says so (§5).
5. **A state that needs attention is not a success exit.** `migrate --status` exits 1 for drift, for a file that
   needs manual review and for an indeterminate failure, with priority; plain pending stays informational (§7).
6. **Status never writes; every state transition holds the runner lock** (§6).

## 3. Failure behaviour

| Event | Behaviour |
|---|---|
| a statement of `up()` throws | `ROLLBACK`; the manager checks the boundary witness (§4.2); exception propagates (CLI: `[FAIL]`, exit 1); ledger untouched; the intent record is removed; file stays pending |
| ledger `INSERT` throws | same rollback; the file's effects are gone with it |
| `COMMIT` throws, or the link dies mid-`COMMIT` | outcome unknown to the client; the next run reads the ledger and the intent record (§4.4); nothing is retried in-process |
| `down()` or ledger `DELETE` throws | `ROLLBACK`; the file stays applied and recorded; later files in the same rollback are not attempted |
| retry | re-run `migrate`; a fixed file applies from a clean state. Edited-after-failure files have no checksum yet, so no drift error |
| rollback of several files | one transaction per file, reverse order; a failure stops the pass with earlier files undone and recorded as removed |
| a file whose `up()` catches a failed statement and continues | on PostgreSQL the transaction is aborted after the failed statement (`25P02`). Wrap the statement in `Database::transaction()`, which nests as a savepoint |
| manifest fast path (M4) | untouched: stored after the loop, cleared by `rollback()`/`reset()` |

A migration that runs a long backfill now holds its locks until the file commits. Split a backfill into its own
file, or declare it non-transactional and batch it (§4.3).

## 4. Transaction boundaries, non-transactional operations and the intent record

### 4.1 What can be refused beforehand and what cannot

| Case | Can it be refused before it takes effect? | Behaviour |
|---|---|---|
| `COMMIT`, `END`, `ROLLBACK`, `ABORT`, `BEGIN`, `START TRANSACTION`, `PREPARE TRANSACTION` through `SchemaBuilder::raw()` or the `Database` statement path | **Yes**, a statement guard looks at the statement before it is sent | `DatabaseException` naming the file and the statement kind; the file rolls back with its earlier statements |
| `PDO::beginTransaction()` on the raw handle while the manager's transaction is open | **Yes**, PDO itself refuses ("already an active transaction") | mapped to a named refusal "opened its own transaction"; nothing committed |
| `COMMIT` inside a `DO` block or a procedure called with `CALL` | **Yes**, the server refuses (`2D000 invalid transaction termination`, checked on PostgreSQL 16) | definite rollback |
| an undeclared `CREATE INDEX CONCURRENTLY`, `VACUUM`, `CREATE DATABASE` and the like | **Yes**, the server refuses inside a transaction block (`25001`, checked for `VACUUM` and `CONCURRENTLY`) | definite rollback, mapped to a named refusal "declare `isTransactional(): false`" |
| `COMMIT` / `ROLLBACK` sent by code the guard cannot see: `$schema->getDatabase()->getDBAdapter()->exec('COMMIT')`, dynamic driver calls | **No** | runaway boundary: §4.2 detects it, §4.4 survives a crash; what ran before the `COMMIT` is committed and cannot be promised undone |
| a file that declares itself non-transactional | not applicable: the operation is outside a transaction by definition | the direct path of §4.3 |

The statement guard is a best-effort refusal, not the safety net. It reads the first keyword of each statement
outside quotes, comments and dollar-quoted bodies and, when it cannot parse a string confidently, treats it as
unverifiable and lets the witness and the record carry the case. `ALTER TYPE ... ADD VALUE` is allowed in a
transaction since PostgreSQL 12 but the new value cannot be used until commit (`55P04`), so a file that adds an enum
value and uses it must be split.

### 4.2 The intent record and the transaction witness

Table `razy_migration_attempts` (same scope and name prefix as the ledger; PostgreSQL only in phase 1):

| Column | Meaning |
|---|---|
| `scope`, `migration`, `direction` | primary key; `direction` is `up` or `down`, so at most one open attempt per file and direction |
| `phase` | `started`, `in_transaction` or `manual_review` |
| `atomic` | `true` for the transactional path, `false` for a declared non-transactional file |
| `started_at`, `detail` | timestamp; short reason text (for a `manual_review` row) |

The record is created and altered only under the runner lock (§6). The atomic path for one file, `up()` shown:

| Step | What happens | Committed when |
|---|---|---|
| 1 | In autocommit, **before** `BEGIN`: `INSERT` the record `(phase = started, atomic = true)` | at once, on the same session that holds the lock (the runner already refuses to start inside a caller transaction, so no transaction is open here) |
| 2 | `Database::beginTransaction()`; remember `txid_current()` as T0; first statement of the transaction: `UPDATE` the record to `phase = in_transaction` | with the file, or never |
| 3 | `up()`, every raw statement passing the guard of §4.1 | with the file, or never |
| 4 | Witness check: `PDO::inTransaction()` is true **and** `txid_current()` equals T0. Otherwise the boundary ended (a `COMMIT`, or `COMMIT; BEGIN` that reopened one): roll back whatever transaction is open, set the record to `phase = manual_review` in autocommit, throw. The ledger is **not** written | n/a |
| 5 | Insert the ledger row (`atomic = 1`) **and delete the record**, in the same transaction | with the file |
| 6 | `COMMIT` | one atomic step: the ledger row, the effects and the absence of the record appear together |

`down()` is the same with `direction = down` and the ledger delete in step 5.

Why this is decidable after any crash (§4.4): the marker `UPDATE` of step 2 is the first statement of the file's
transaction, so any commit of file work, including a runaway `COMMIT`, commits `in_transaction` with it. If the
transaction rolls back, or the session dies before commit and the server rolls it back, the record still says
`started`. The witness of step 4 uses a server transaction id, not only `PDO::inTransaction()`, because
`COMMIT; BEGIN` leaves PDO believing a transaction is open (verified on PostgreSQL 16: `inTransaction()` is true and
`txid_current()` differs).

A failure handler that catches an exception first runs the same witness check. Only when the boundary is intact does
it roll back, and only after a rollback that definitely happened does it delete the record. If the connection is
gone it touches nothing: the record is already on disk.

### 4.3 Declared non-transactional files

`Migration::isTransactional(): bool`, default `true`. A file that must run outside a transaction (`CREATE INDEX
CONCURRENTLY`, a batched backfill) overrides it to `false`. The declaration is per file and per migration class,
covers `up()` and `down()`, and is the only way to run a file non-atomically. One concern per file: a declared file
should hold the non-transactional statement and little else.

| Step | What happens |
|---|---|
| 1 | Autocommit, before the work: `INSERT` the record `(phase = started, atomic = false)`. It is committed before `up()` starts |
| 2 | `up()` runs statement by statement, each its own transaction |
| 3 | On success: one short transaction inserts the ledger row (`atomic = 0`) and deletes the record, so they appear together |
| failure or crash after 1 | the record stays. Nothing can say how far the file got, so the record **is** the manual-review state (§4.5); no write is needed to create it, which is why it survives a hard crash |

If the process dies between 2 and 3, or in the commit of 3 with an unknown outcome, the record is still there with no
ledger row (or both are gone together). A declared file is therefore never reported as plain pending after a partial
run, and it never re-runs automatically.

### 4.4 Outcome matrix (what the next run finds, and decides)

| Where the run ended | Ledger row | Record | Decision, under the runner lock |
|---|---|---|---|
| before step 1 | no | none | nothing happened |
| atomic, anywhere before `COMMIT`; error, crash or lost connection | no | `started` | the server rolled everything back; the marker never committed; **delete the record, run the file normally** |
| atomic, `COMMIT` outcome unknown (link died inside `COMMIT`) | no (rolled back) | `started` | same as the row above: read from the database, nothing guessed |
| atomic, `COMMIT` outcome unknown (it did commit) | yes | none | applied; nothing to do |
| atomic, a runaway `COMMIT`, process alive | no | `manual_review` (set in step 4) | blocked, §4.5 |
| atomic, a runaway `COMMIT`, then a crash before step 4 | no | `in_transaction` | the marker committed with the runaway commit: blocked, §4.5 |
| declared non-transactional, any failure or crash after step 1 | no | `started`, `atomic = false` | blocked, §4.5 |
| declared, unknown outcome of the closing transaction of step 3 | yes, and the record gone | none | applied. The ledger insert and the record delete are one commit, so this is the only "yes" outcome |
| declared, same unknown outcome, the commit did not happen | no | `started`, `atomic = false` | blocked, §4.5 |
| `down()`, atomic, crash or lost connection | yes (unchanged) | `started`, `direction = down` | rolled back; delete the record, the file is still applied and the next rollback runs it |
| `down()`, declared non-transactional, any failure after step 1 | yes (not yet removed) | `started`, `atomic = false`, `down` | blocked, §4.5 |

Residual, stated rather than hidden (risk R1): a file that **bypasses the guard**, sends a bare `ROLLBACK` (not a
`COMMIT`) through the raw handle, then writes in autocommit, and whose process dies before the witness check of step
4 can run, leaves `started` with partial committed work and no evidence. The next run would treat it as clean. It
needs four conditions together and only arises from code that drives transactions by hand on the raw PDO handle,
which §6 already refuses to support; with the process alive the same file is caught by step 4.

### 4.5 The manual-review state

A record in `manual_review`, a record in `in_transaction` with no ledger row, or any record with `atomic = false`
**blocks automatic runs for its scope**: `migrate()`, `rollback()` and `reset()` refuse to start with a message that
names the files and says "manual review". There is no flag that skips the block; `--force` keeps meaning "proceed
despite checksum drift" and does not touch it.

The way out is a verb that states the **end state of the file** and runs under the runner lock for one explicit module
(never in a bulk pass, never from an unnamed run):

```
migrate <dist> <module> --resolve=<file>:applied        # the file's effects are fully in place
migrate <dist> <module> --resolve=<file>:not-applied    # the file's effects are fully absent
```

For an `up` record, `applied` inserts the ledger row (`atomic = 0`, checksum of the file) and deletes the record, and
`not-applied` deletes the record. For a `down` record, `applied` keeps the row (the file is still applied) and
`not-applied` removes the row. Each does its two writes in one transaction. The operator asserts the state; the
manager does not verify it. The verbs ship in the same pull request as the block (§8, PR 2), so the block is never a
dead end.

Non-transactional side effects listed in §2 that remain after a definite rollback are not "half-applied files": the
file is plainly pending and re-runs.

## 5. Drivers

| Driver | `Driver::supportsTransactionalDdl()` | Phase 1 behaviour |
|---|---|---|
| PostgreSQL | `true` | contract §2 and the protocol of §4 apply. Verified on PostgreSQL 16 by the tests of §10 |
| MySQL / MariaDB | `false` | **No claim is made. Not verified: no MySQL or MariaDB server was available, and nothing in this proposal or its tests ran against either.** The vendors document that most DDL statements commit implicitly, which is why a wrapper is not attempted here. Behaviour is unchanged from today: no wrapper, no intent record, no `atomic` value. A later proposal needs its own run on each server |
| SQLite | `false` | **Not enabled in phase 1.** SQLite does support transactional DDL, so this is a scope decision, not a limit. Phase 1 leaves SQLite exactly as it behaves today (the characterisation test `testTodaySqliteIsAlsoNotAtomicAndStaysPending` pins it): no wrapper, no intent record, no `atomic` value. Enabling it needs the §4 protocol proved against SQLite's own locking (its lock is a file lock, and the transaction-id witness has no SQLite equivalent), as a separate change |
| custom `Driver` subclass | `false` by default | opt in by overriding; unchanged until then |

On a driver with the flag `false` the manager behaves exactly as it does today, so `isTransactional()` is read but
has no effect, and the CLI prints `[atomicity not enabled for this driver]` per module so nothing is presented as
atomic.

## 6. Locks, status and nesting

**Runner lock (RZ-MIGRATE-LOCK).** `MigrationLock::run()` refuses to start inside a caller transaction
(`requireAvailableAdapter`), acquires a session-level advisory lock, runs the manager's closure, then rolls back any
transaction still open and releases the lock (`runLocked`). The file transaction opens and closes inside that
closure, so the lock outlives every commit and rollback and is never held by a transaction. `runLocked`'s
rollback-before-unlock stays as a backstop and should not fire on the atomic path. `pg_advisory_xact_lock()` inside
`up()` is fine; a session-level `pg_advisory_lock()` is not undone by `ROLLBACK` (§2).

**Which operation may write, and under which lock.**

| Operation | Writes | Lock |
|---|---|---|
| `migrate()`, `rollback()`, `reset()` | ledger, intent records, tracking-table DDL (`ensureTrackingTable()`), recovery of §4.4 | the runner lock for the scope, held for the whole pass |
| `--resolve` | ledger and one record, one transaction | the runner lock, explicit module |
| `getStatus()`, `verifyChecksums()`, `getApplied()`, `getPending()`, CLI `--status` | **nothing** | none |

`--status` **never modifies a table without a lock, and in fact never modifies one at all.** The read paths no longer
call `ensureTrackingTable()`; a missing ledger, meta or attempts table reads as "empty" (every file pending, no
record), and the first locked run creates them. A transition of the intent record (the auto-clear of a `started`
record, the flip to `manual_review`, a resolve) is a write and happens only inside the closure of
`withRunnerLock()`: the code that writes records goes through one private method that asserts the lock is held by this
session, so a future caller cannot reach it from a status path. If the lock is held elsewhere the transition is
refused with the existing lock-timeout error and the record is untouched
(`testContractAnInterruptedRecordIsOnlyClearedWhileHoldingTheRunnerLock`).

Status derives what it shows in memory, from reads only:

- a `started` atomic record while the runner lock of that scope is held by another session reads as `running`. The
  probe is a read-only query on `pg_locks` for the advisory lock's two keys (`MigrationLock::postgresKeyPair()`),
  verified on PostgreSQL 16 including negative keys;
- a `started` atomic record with the lock free reads as `pending` (or `applied` for a `down` record): nothing was
  committed, the next run clears it;
- a `manual_review` record, an `in_transaction` record, or any non-atomic record reads as `manual_review`.

**The file's own transaction.**

| What `up()` does | Result |
|---|---|
| nothing special | runs inside the manager's transaction |
| `Database::beginTransaction()` / `commit()` / `rollback()`, or `Database::transaction()` | nests as a savepoint (`Transaction` already does this); rolled back with the file |
| `PDO::beginTransaction()` directly | **refused**: `DatabaseException` "opened its own transaction", before anything is committed or recorded |
| raw `COMMIT`, `ROLLBACK` or `BEGIN` through `raw()` | refused by the statement guard **before it is sent** (§4.1); the file rolls back with its earlier statements |
| the same through the raw PDO handle | cannot be refused beforehand: detected by the witness (§4.2), the file is never recorded, and a record in `manual_review` survives a crash (§4.4) |

## 7. Status and exit codes

`getStatus()` rows gain keys (existing keys unchanged):

| Key | Values |
|---|---|
| `state` | `applied`, `pending`, `running`, `manual_review`. Checksum drift stays in `verifyChecksums()` as today and is rendered as `[DRIFT]` |
| `atomic` | `true`, `false`, or `null` (pending, a row written before this change, or a driver without the capability) |

Ledger gains one column, `atomic SMALLINT NULL` (`1` committed in one transaction, `0` declared non-transactional,
`NULL` unknown). There is no `state` column in the ledger: in-flight and blocked states live only in the intent
record, so `getAppliedWithChecksum()`, `getApplied()`, `getPending()` and `verifyChecksums()` need no filter.

`migrate <dist> --status` exit codes (**staged**, ruling of the Chief):

| Exit | Meaning |
|---|---|
| 1 | checksum drift; a file in `manual_review`; an indeterminate failure (the database or a module's config cannot be read, the intent table cannot be read, the lock probe fails). **Highest priority** |
| 2 | only with `--check`: no condition of exit 1, and at least one file pending or running |
| 0 | everything else, including **plain `--status` with pending files** (informational mode, unchanged), and `--check` with nothing pending |

So drift together with a pending file exits 1 with and without `--check`
(`tests/repro/migration-status-exit.sh`, scenario 3), a plain pending file exits 0 for `--status` and exactly 2 for
`--status --check` (scenario 1), and a half-applied declared file exits 1 (scenario 2). After a complete rollback the
file is an ordinary pending one; that is what makes plain pending an honest "not yet run".

`--status` also stops printing `[OK] Migration pass complete.` for a read-only run.

**Not part of this proposal:** changing what plain `--status` returns for pending files, at release N+2 or any other
time. Every pipeline that runs `--status` informationally depends on exit 0 today, so a default change needs its own
compatibility decision, notice period and changelog entry. This proposal schedules none.

## 8. Rollout, deprecation, CHANGELOG

| Release | Behaviour |
|---|---|
| N | Atomic by default on PostgreSQL. `Migration::isTransactional()` permanent. Intent record, manual-review state and the `--resolve` verbs. `--check` added; drift, manual review and indeterminate failure exit 1. `getStatus()` rows gain `state` and `atomic`; status paths no longer write. Raw `PDO::beginTransaction()` in a migration refused. **No global off switch of any kind: no flag, no setter, no config key** |
| later | nothing scheduled for the exit-code default (§7) |

Pull requests, each small and reviewed on its own; the first implementation is PR 2 and does not merge without
everything in it:

1. Read-only status paths (no `ensureTrackingTable()` on reads), the `state` and `atomic` keys, the CLI exit codes
   and `--check`, ledger column `atomic`. No behaviour change for applying files.
2. `Driver::supportsTransactionalDdl()`, `Migration::isTransactional()`, the intent table, the statement guard, the
   transaction witness, `applyFile()` / `inFileTransaction()` on PostgreSQL for `up`, recovery under the lock, the
   manual-review block and the `--resolve` verbs, the contract tests unskipped, the characterisation tests deleted.
3. `rollbackMigrations()` on the same machinery (`down` records); the `25001` and `2D000` mappings.
4. The advisory lint (static scan of `SchemaBuilder::raw()` literals for declared-only statements, warning only).

Draft `changelog/unreleased/RZ-G1.md` entry (written with PR 2, not before, so the changelog never announces
unshipped behaviour):

> **RZ-G1** — **Data integrity, behaviour change, check before you upgrade:** on PostgreSQL a migration file's
> `up()` and its ledger row now commit in one transaction, and so do `down()` and the removal of its row. Before, a
> failing statement left the earlier statements committed with no ledger row, the file showed as pending, and the
> retry stopped on the leftover. Only effects inside a transaction that was rolled back are undone: sequence values,
> session-level locks and anything outside the database are not. **A migration that issues `CREATE INDEX
> CONCURRENTLY`, `VACUUM` or another statement PostgreSQL refuses inside a transaction must declare
> `public function isTransactional(): bool { return false; }`; there is no global switch.** A declared file is
> recorded in `razy_migration_attempts` before it runs; if it, or any file whose transaction boundary the migration
> itself ended, is interrupted, the run stops with "manual review" until an operator states the file's end state with
> `migrate <dist> <module> --resolve=<file>:applied|not-applied`. **A migration that opens its own transaction with
> `PDO::beginTransaction()` is refused; use `Database::beginTransaction()` or `Database::transaction()`, which nest
> as savepoints.** `getStatus()` rows gain `state` and `atomic`, and `getStatus()`, `verifyChecksums()` and
> `migrate --status` no longer create or alter tables. `migrate --status` exits 1 for drift, a file needing manual
> review or an indeterminate failure, and takes `--check` (exit 2 when files are pending); plain `--status` with
> pending files still exits 0. MySQL, MariaDB and SQLite behave exactly as before; atomicity is not enabled for them
> and was not verified on MySQL or MariaDB.

## 9. Implementation sketch (not the implementation)

All names are in `src/library/Razy/Database/MigrationManager.php` unless noted; line numbers are `f9a5319`.

| Function | Change |
|---|---|
| `migrate()` `:445` | under the lock, before the loop: `recoverAttempts()`; refuse when a blocking record exists; in the loop replace `up()` + `recordMigration()` with `applyFile($name, $batch, $path, $migration)` |
| `recoverAttempts()` *(new)* | the decisions of §4.4 for this scope, only called with the lock held (asserted); deletes clean `started` atomic records, leaves blocking ones |
| `applyFile()` *(new)* | `supportsTransactionalDdl() && isTransactional()` → `inFileTransaction()`; declared non-transactional → the direct path of §4.3; other drivers → today's code |
| `inFileTransaction()` *(new)* | steps 1-6 of §4.2: record, `Database::beginTransaction()` (so savepoints and `SchemaBuilder::run()`'s `inTransaction()` check keep working), marker, run, witness, ledger write plus record delete, `commit()`; on `Throwable`, witness first, then roll back only an intact boundary, `clearStatementPool()`, delete the record only after a definite rollback; map `PDOException` "already an active transaction", `25001`, `2D000` to named refusals |
| `StatementGuard` *(new, one concern, small)* | first-keyword scan of §4.1, applied on the `SchemaBuilder::raw()` and `Database` statement path for the duration of a file |
| `rollbackMigrations()` `:675` | PR 3: the same machinery with `direction = down`; a file missing on disk keeps today's behaviour (row removed only) |
| `ensureTrackingTable()` `:185` | called **only** from locked paths; creates the attempts table; `ADD COLUMN IF NOT EXISTS atomic` on PostgreSQL, tolerant duplicate-column handling elsewhere |
| `getStatus()` `:590`, `verifyChecksums()` `:361`, `getApplied()` `:318` | no `ensureTrackingTable()`; a missing table reads as empty; `getStatus()` adds `state`, `atomic` and the in-memory derivation of §6 |
| `resolveAttempt()` *(new)* | the two end states of §4.5, under the lock |
| `Migration.php` | `isTransactional(): bool` returning `true` |
| `Driver.php` | `supportsTransactionalDdl(): bool` returning `false`; `Driver/PostgreSQL.php` overrides to `true` |
| `MigrationLock.php` | an `isHeldBySession()` check for the assertion above; no other change |
| `src/system/terminal/migrate.inc.php` `:192` | `$renderStatus` returns drift, manual-review and pending counts; exit codes of §7; `--check`, `--resolve`; `[atomicity not enabled for this driver]` line; drop the `[OK]` line in status mode |

### Prototype evidence

Revision 1 carried a throwaway patch (about 120 changed lines, not committed) for the atomic path without the intent
record: all 12 contract tests of that revision passed against it, and of the existing migration suites (142 tests,
live PostgreSQL 16) 141 passed and 1 changed expectation
(`testPostgresMigrationRollsBackOpenTransactionBeforeUnlock`, "left a database transaction open" becomes "opened its
own transaction"; the implementation PR updates that expectation). That prototype found that checking the
transaction **after** the ledger write records a raw `COMMIT` file as applied, which is why §4.2 checks before it.

Revision 2 added no prototype, because this round changes the proposal and the reproduction only. What was checked
directly on PostgreSQL 16, with a script that touched nothing but a database it created and dropped:

- a runaway `COMMIT` commits the in-transaction marker, so another session reads `in_transaction`;
- after a rolled-back transaction the marker still reads `started`;
- after `COMMIT; BEGIN` through the raw handle `PDO::inTransaction()` is true and `txid_current()` has changed;
- a held advisory lock with two integer keys is visible to a reader of `pg_locks`, and gone after unlock, for positive
  and negative keys;
- `COMMIT` inside a `DO` block or a `CALL`ed procedure in a transaction block fails with `2D000`; `VACUUM` fails
  with `25001`.

The 22 contract tests of this revision (11 carried over from revision 1 and adjusted, 11 new) have **not** been run
against an implementation; they were run only against the current code, where each fails on a `CONTRACT:` assertion (§10). That they pass against a
correct implementation is unverified until PR 2.

### Risks

| # | Risk | Mitigation |
|---|---|---|
| R1 | A boundary the guard cannot see (raw PDO `COMMIT` / `ROLLBACK`). `COMMIT`: the work before it is committed; detected in-process and by the committed marker after a crash. Residual: a bare `ROLLBACK` through the raw handle plus later autocommit writes plus a crash before the witness runs (§4.4) | statement guard, transaction-id witness, independent record, manual review; the residual needs four conditions and code that drives transactions by hand; documented in the changelog |
| R2 | Authors whose files catch a failed statement and carry on | PostgreSQL aborts the transaction (`25P02`); document the savepoint pattern (§3) |
| R3 | Lock duration: a long file holds its locks to commit | document; split backfills; consider `SET LOCAL lock_timeout` per file later |
| R4 | Statement pool and plan cache after a rolled-back DDL | `clearStatementPool()` after a rollback, as `migrate()` already does before the loop |
| R5 | `--status` used to run DDL without the lock (the self-heal of `ensureTrackingTable()`), and two processes could both add columns | removed: status paths never write (§6); `ensureTrackingTable()` runs under the lock only; `ADD COLUMN IF NOT EXISTS` stays as defence in depth |
| R6 | Legacy ledger rows were written non-atomically and cannot be classified | `atomic` is `NULL`, shown as unknown, never as atomic |
| R7 | Existing third-party files with `CONCURRENTLY` or `VACUUM` start failing after the upgrade | the `25001` mapping names the file and the fix; nothing is recorded; changelog says check before upgrading; the lint is a follow-up |
| R8 | An author who relied on "partial progress survives a failure" (resumable backfills) | declare `isTransactional(): false`; the record makes the resume an explicit operator step |
| R9 | `Database` and `Transaction` track the nesting level themselves | always go through `Database::beginTransaction()`; reset with `resetAfterPdoRollback` if PDO's state diverges (asserted by `testContractADirectPdoCommitIsDetected...`) |
| R10 | A blocked scope is an outage for that module's deploys | the block is by design; PR 2 ships the `--resolve` verbs with it; status says which files and why |
| R11 | An extra autocommit write per file (record) and an extra read (`txid_current()`) | measured to be negligible next to the DDL; the record also makes `running` observable |
| R12 | `pg_locks` probe for `running` needs read access to `pg_locks` (granted to every role by default) | if the probe fails, status reports an indeterminate failure (exit 1), never a guess |

## 10. Test plan

Safety first. `MigrationAtomicityTest` and `tests/repro/migration-status-exit.sh` run **only** in a database they
create for the run and drop at the end:

- the database is named `rzg1_<16 hex>`, generated from a CSPRNG; the tools refuse to run when that name already
  exists, when `current_database()` is not that name, or when an object named like a fixture (`razy_migrations`,
  `razy_migration_attempts`, `rz_demo_a`, `rz_demo_b`) is already in it. They abort; they never drop to make room;
- the only drop is `DROP DATABASE` of a name that matches the generated pattern, after the tool created it. There is
  no fixed-name `DROP` or `DELETE`;
- the pre-existing database in `RAZY_TEST_PGSQL_DB` is connected to only to run `CREATE DATABASE` / `DROP DATABASE`.
  The role needs `CREATEDB`; without it the PHPUnit class skips and the script exits 2 with a message;
- configuration is read with strict patterns (host, port, user, database name) and a value that does not match is
  refused without being printed. The script passes values over stdin to a JSON data file read by a static config; no
  value is interpolated into shell-generated PHP source;
- messages never carry host, port, user, password or DSN: `Database::connectWithDriver()` already swallows driver
  exceptions, the PHPUnit helpers fail with a fixed text, the script's `psql` errors are discarded and its CLI output
  is whitelisted line by line.

Runs (all on PostgreSQL 16, throwaway server):

| Run | Command | Expected |
|---|---|---|
| normal suite | `RAZY_TEST_PGSQL_HOST=... vendor/bin/phpunit tests/MigrationAtomicityTest.php` | the 4 `testToday*` pass, the 22 contract tests skip |
| opt-in contract | `RAZY_RZ_G1_CONTRACT=1 ... phpunit tests/MigrationAtomicityTest.php` | **22 expected failures** on the current code, each on a `CONTRACT:` assertion or "was expected to fail"; 0 after PR 2 |
| CLI script, observation | `RAZY_PHAR=... RAZY_TEST_PGSQL_HOST=... tests/repro/migration-status-exit.sh` | prints, exits 0 |
| CLI script, contract | the same with `RAZY_RZ_G1_CONTRACT=1` | **5 expected failures** today (`CONTRACT FAILED` lines), exit 1; none after PR 2 |
| migration area | `MigrationLockTest`, `MigrationTest`, `MigrationGovernanceTest`, `MigrateCommandTest` | green, unchanged |

Contract tests and the clause each pins:

| Contract clause | Tests |
|---|---|
| §2.1, §2.2 all or nothing; complete rollback = plain pending | `AFailingSecondStatement...`, `ALedgerWriteFailure...`, `AFailingDown...`, `ALedgerDeleteFailure...`, `EarlierFilesStayApplied...`, `AnUncommittedFileIsInvisible...`, `ABalancedInnerTransaction...` |
| §4.1 refused beforehand | `ATransactionControlStatementIsRefusedBeforeItIsSent`, `AFileThatOpensItsOwnPdoTransaction...`, `AnUndeclaredNonTransactionalStatement...` |
| §4.2 independent record, committed before the work, removed with the ledger row | `AnIntentRecordIsCommittedBeforeTheFileRuns...` |
| §4.2 witness: runaway `COMMIT`, `COMMIT; BEGIN` | `ADirectPdoCommitIsDetected...`, `ACommitThatReopensATransactionIsStillDetected` |
| §4.3 declared file visible, recorded before it runs | `ADeclaredNonTransactionalFileRunsOutside...` |
| §4.4 `up`: connection lost mid-file, atomic and declared; after a runaway commit; during `COMMIT` | `ALostConnectionDuringAnAtomicFile...`, `...DeclaredNonTransactionalFileRequiresManualReview`, `ALostConnectionAfterARunawayCommit...`, `AConnectionLostDuringCommit...` |
| §4.4 `down`: connection lost, atomic and declared | `ALostConnectionDuringDown...`, `AnInterruptedNonTransactionalDown...` |
| §4.5 block until resolved | the `manual review` assertions of the tests above |
| §6 status writes nothing; transitions need the lock; `running` | `StatusNeverModifiesTheDatabase`, `AnInterruptedRecordIsOnlyClearedWhileHoldingTheRunnerLock` |
| §7 exit codes | CLI script scenarios 1 (pending: plain 0, `--check` exactly 2, apply non-zero), 2 (manual review: 1), 3 (drift plus pending: 1) |

Tests added with the PRs, not yet written (they need the implementation): the `--resolve` verbs (all four end states,
refusal without an explicit module, refusal while the lock is held); the statement guard against a table of
statements (comments, quotes, dollar-quoted bodies, multi-statement strings); `getStatus()` on a driver without the
capability (unchanged output, no attempts table); driver-double tests for the capability flag.

Known gaps in the plan: a `COMMIT` that committed on the server while its acknowledgement was lost cannot be forced
deterministically; it is covered by the decision table (ledger row present and no record), and the opposite outcome by
`AConnectionLostDuringCommit...`. Nothing ran on MySQL, MariaDB or SQLite beyond the SQLite characterisation test.

## 11. Open decisions

1. The shape of the `--resolve` verbs (§4.5): `applied` / `not-applied` as end states, or two verbs
   (`--mark-applied`, `--discard`). Needed before PR 2.
2. Whether a blocked scope should still allow `rollback()` of **earlier, unrelated** files. Recommended: no (the
   block is per scope; the operator resolves first).
3. Whether the record should also be written on a separate connection. Recommended: no. The runner holds no
   transaction when it writes it, a second connection adds no crash safety, and it adds a connection per run.

Decided by the Chief and now in the text: staged exit codes (§7), SQLite not enabled in phase 1 (§5), no global
switch (§2.4, §8), runaway boundaries handled in the first implementation (§4, §8).

## 12. Out of scope

Choosing between migration histories, refusing a foreign history in the same database, and anything about a specific
application. This proposal changes how one file is applied and recorded, nothing about which files are chosen.
