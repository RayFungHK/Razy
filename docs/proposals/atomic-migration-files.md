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

Revision 3 (fix round 2, after an independent review and a maintainer ruling on R1). Changes against revision 2:
**R1 is handled conservatively and stays an open risk, not a fixed one**: once the run lock is gone, every leftover
intent record in `started` is manual review, never cleared and never re-run automatically; this also means an
ordinary crash needs a manual check (§4.4, §4.5, R1). The residual is reachable through the public
`Database::rollback()` and `commit()` as well, not only through raw PDO code, and that route can be refused beforehand
(§4.1, proposed). `down()` with a runaway `COMMIT` is in the outcome matrix and the block rule is one rule for both
directions (§4.4, §4.5). Unconditional sentences that R1 contradicts are qualified, and the changelog draft names the
limit (§8). The PostgreSQL capability flag cannot be overridden (§5), the SQLite pin stays (§8), and `--status` reads a
running non-atomic attempt as `running` (§6).

Revision 4 (fix round 3, after the second independent review). **N1:** after a failed SQL statement the txid witness
is unreadable (`25P02`) and `PDO::inTransaction()` cannot tell the original transaction from a reopened one, so a run
may remove its own record only on a **savepoint proof** of a definite rollback; where the proof fails the record is
kept (§4.2, §4.4). R1 is still open, not fixed. **N2:** the driver registry is a second route to a global off switch;
a refusal is proposed, not built (§5).

Revision 5 (fix round 4, after the third independent review and the maintainer's rulings). The manager decides from the
**actual PDO driver** and refuses before any file when it is `pgsql` and the capability flag is false, contradictory or
unconfirmable; refusal at `registerDriver()` is not adopted (§5). The pre-refusal of an unbalanced public
`commit()` / `rollback()` is adopted for the implementation, still a proposal (§4.1). A run removes its own record only
when six conditions all hold, including a run token and the real top-level `ROLLBACK`; anything unclear keeps the
record (§4.2). The `manual_review` write has a bounded wait, a `COMMIT` the server refused is manual review, and the
residuals are listed (§2.2, §4.4). R1 is still open, not fixed.

Revision 6 (fix round 5, after the fourth independent review and a maintainer ruling). The `manual_review` write uses a
configurable **positive** `lock_timeout` (default 2 s, its own setting, applied with `SET LOCAL` in that write's own
transaction only; on timeout the record is kept and a rerun is blocked) (§4.2, §11). A custom driver's opt-in and the
PDO-driver refusal are one rule (§5). The condition-6 contract test now commits the other round's token before step 2,
which is the only way a conforming implementation can see it (§10). R1 is still open, not fixed.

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
   the ledger write, the file's rows, tables and ledger row are gone and, **when the handler proved the rollback
   definite (§4.2)**, the file is plainly `pending`. Where it cannot prove it (a `COMMIT` that the server refused leaves
   no open transaction to prove anything on; a file that released the witness savepoint) the effects are gone all the
   same, but the file is manual review: a deliberate false positive that costs one manual step. **Only effects inside a
   transaction that definitely rolled back are promised undone.** Not promised, and not claimed anywhere in this proposal:
   - sequence values consumed by `nextval()` / `setval()` (a rolled-back transaction leaves a gap);
   - session-level state: `pg_advisory_lock()`, `SET` outside `SET LOCAL` that was committed, prepared statements, and
     **the runner lock itself**: a file that runs `SELECT pg_advisory_unlock_all()` drops the session-level runner lock
     and a rollback does not bring it back (probed). The run then no longer holds its lock, so its record is kept
     (§4.2 condition 1) and a second runner is refused by the block; the outcome is conservative, but the lock is
     not defended (residual, §4.4);
   - effects outside the transaction: other connections, `dblink` or foreign-table writes, files, HTTP, caches,
     anything the PHP code of `up()` does that is not a statement on the manager's connection;
   - anything a file commits itself (a runaway boundary, §4.1) and anything a file declares non-transactional.
3. **Decide from the database, never from a guess; when the database cannot say, stop.** After a crash, a lost
   connection or an unknown `COMMIT` outcome the next run reads the ledger and the intent record under the runner lock
   (§4.4). A ledger row with no record is applied. Anything else that a run left behind is a leftover record and is
   **manual review**: the manager does not infer from a leftover record what was committed, because it cannot (R1), and
   it never clears one or re-runs its file by itself. The manager never retries a transaction itself (RZ-DB-RETRY
   already forbids it).
4. **Never silently degraded.** A file that cannot run in a transaction runs outside one only because the file says
   so, and a recoverable record exists **before** it runs (§4.3). There is no global switch, no manager setter and no
   CLI flag that turns atomicity off. A driver without verified transactional DDL says so (§5).
5. **A state that needs attention is not a success exit.** `migrate --status` exits 1 for drift, for a file that
   needs manual review and for an indeterminate failure, with priority; plain pending stays informational (§7).
6. **Status never writes; every state transition holds the runner lock** (§6).

## 3. Failure behaviour

| Event | Behaviour |
|---|---|
| a statement of `up()` throws | the manager first proves the boundary intact (§4.2: `ROLLBACK TO` the witness savepoint, then the txid equals T0; the txid alone is unreadable after a failed statement). Proven: `ROLLBACK`, and only after that rollback returned the intent record is removed; the file stays pending. **Not proven**, boundary ended, or connection gone: the record is **kept** (`manual_review`, or `started`, which is manual review once the lock is gone). Exception propagates (CLI: `[FAIL]`, exit 1); ledger untouched |
| ledger `INSERT` throws | the same proof and rollback; the file's effects are gone with it |
| `COMMIT` throws, or the link dies mid-`COMMIT` | outcome unknown to the client (a `COMMIT` the server refused leaves no open transaction, so the proof cannot hold: manual review, §2.2); the next run reads the ledger and the intent record (§4.4): a ledger row and no record is applied, a leftover record is manual review; nothing is retried in-process |
| `down()` or ledger `DELETE` throws | the same proof as the first row (§4.2, `direction = down`). Proven: `ROLLBACK`, then the record is removed, the file stays applied and recorded, later files in the same rollback are not attempted. **Not proven**: the record is kept and the scope is blocked (§4.4 `down` rows) |
| retry | after an in-process failure whose rollback was proven definite (§4.2): re-run `migrate`, a fixed file applies from a clean state, and an edited-after-failure file has no checksum yet, so no drift error. After a crash or a lost connection the file is manual review first (§4.4) |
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
| an unbalanced `$schema->getDatabase()->commit()` or `->rollback()`: no `beginTransaction()` of the file's own before it, so it takes `Transaction`'s level below the manager's and ends the real PDO transaction (`Transaction.php:91-139`, level 1 to 0). This is Razy's **public** API; no statement string reaches the guard | **Yes. Adopted for the implementation by the maintainer ruling; still a proposal, nothing built, nothing verified**: while a file runs, `Transaction` carries a floor equal to the level the manager opened. `commit()` / `rollback()` that would take the level below the floor throw a `TransactionException` that names the file and the call. Legal nesting is untouched: a `beginTransaction()` raises the level above the floor, so its matching `commit()` / `rollback()` and every `Database::transaction()` (including one that catches a failure and carries on) stay savepoints (§6). Contract tests: the two `Proposed...Refused` tests and `...KeepsLegalNestedSavepointsAndACaughtFailureWorking` (§10). No prototype exists; whether `Transaction` can carry the floor without an API change is for PR 2 to prove | with the refusal: definite rollback, nothing committed. **Without it (today's code, until PR 2): the route is open**, and behaves like the two rows below (`commit()`: a runaway `COMMIT`; `rollback()`: R1) |
| `COMMIT` sent by code the guard cannot see: `$schema->getDatabase()->getDBAdapter()->exec('COMMIT')`, dynamic driver calls | **No** | runaway boundary: §4.2 detects it while the connection lives, and the committed `in_transaction` marker survives a crash (§4.4); what ran before the `COMMIT` is committed and cannot be promised undone |
| `ROLLBACK` sent by code the guard cannot see: `exec('ROLLBACK')` on the raw PDO handle (and, until the refusal above exists, the unbalanced public `rollback()`) | **No** (raw handle) | R1. If the file then reaches step 4 without an exception, the step 4 witness catches it (`PDO::inTransaction()` is false) and the record goes to `manual_review`. If a later statement fails instead (the step 4 witness is not reached, and the txid is unreadable), the handler's proof of §4.2 fails (`ROLLBACK TO` the witness savepoint fails, or the txid is not T0) and it keeps the record, also when the file reopened a transaction with `BEGIN`. If the connection is lost before either runs, the marker `UPDATE` has rolled back with the transaction, so the record reads `started`, exactly as after an ordinary crash. §4.4 treats every leftover `started` as manual review, so the file is never re-run automatically; the record cannot say whether later writes were committed |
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
| `run_id` | a random 128-bit token drawn from a CSPRNG once per run (never derived from a pid or a time), written at step 1 and kept in the manager's memory. It is what "this round's record, exactly" means in §4.2 |
| `phase` | `started`, `in_transaction` or `manual_review` |
| `atomic` | `true` for the transactional path, `false` for a declared non-transactional file |
| `started_at`, `detail` | timestamp; short reason text (for a `manual_review` row) |

The record is created and altered only under the runner lock (§6). The atomic path for one file, `up()` shown:

| Step | What happens | Committed when |
|---|---|---|
| 1 | In autocommit, **before** `BEGIN`: `INSERT` the record `(run_id, phase = started, atomic = true)`; remember `pg_backend_pid()` | at once, on the same session that holds the lock (the runner already refuses to start inside a caller transaction, so no transaction is open here) |
| 2 | `Database::beginTransaction()`; remember `txid_current()` as T0; first statement of the transaction: `UPDATE` the record to `phase = in_transaction`; then `SAVEPOINT razy_rz_g1_witness` (a name `Transaction` never uses; it names its own `razy_sp_<level>`) | with the file, or never |
| 3 | `up()`, every raw statement passing the guard of §4.1 | with the file, or never |
| 4 | Witness check (no exception, so the transaction is not aborted and the txid is readable): `PDO::inTransaction()` is true **and** `txid_current()` equals T0. Otherwise the boundary ended (a `COMMIT`, or `COMMIT; BEGIN` that reopened one): roll back whatever transaction is open, set the record to `phase = manual_review` in autocommit, throw. The ledger is **not** written | n/a |
| 5 | Insert the ledger row (`atomic = 1`) **and delete the record**, in the same transaction | with the file |
| 6 | `COMMIT` | one atomic step: the ledger row, the effects and the absence of the record appear together |

`down()` is the same with `direction = down` and the ledger delete in step 5.

What the record can and cannot say after a crash (§4.4): the marker `UPDATE` of step 2 is the first statement of the
file's transaction, so a **commit** of file work, including a runaway `COMMIT`, commits `in_transaction` with it:
that case is decidable. A **rollback** is not: if the transaction rolls back, or the session dies before commit and
the server rolls it back, the record still says `started`, and a rollback the manager did not see (R1) followed by
committed writes leaves the same `started`. So `started` after a lost run means only "the run did not finish"; it
does not mean "nothing was committed", and §4.4 never reads it that way. The witness of step 4 uses a server
transaction id, not only `PDO::inTransaction()`, because `COMMIT; BEGIN` leaves PDO believing a transaction is open
(verified on PostgreSQL 16: `inTransaction()` is true and `txid_current()` differs).

**The failure handler cannot use the txid alone.** After any failed SQL statement PostgreSQL aborts the transaction
and `SELECT txid_current()` fails with `25P02`; `PDO::inTransaction()` is then true for the original transaction and
for one the file reopened with a raw `BEGIN`. So an ordinary failing statement (A) and "raw `ROLLBACK`, a write, raw
`BEGIN`, a failing statement" (B) look identical to the step 4 witness and leave the same `started` record, while B's
write is committed (second independent review, finding N1; pinned as a known residual by
`testKnownResidualR1DAFailedStatementHidesTheTxid...`). A handler that removed its record on that evidence would
let the next run re-run the file over committed work, with the process alive and the lock held. The proposal
therefore never removes the record on the strength of `inTransaction()` or the txid.

**Proof of a definite rollback (conditions 3 to 5 of the six below; a run removes its own record only when all six hold).** After an exception the
handler does, in this order:

1. `ROLLBACK TO SAVEPOINT razy_rz_g1_witness`. It succeeds only if that savepoint still exists in the open
   transaction, which means the transaction the manager opened is the open one and was not ended and reopened. It
   also clears the aborted state, so the next step can read the txid.
2. Read `txid_current()` and compare it with T0. This catches a file that ended the transaction, reopened one and
   created a savepoint of the same name in it (a transaction id cannot be T0 in another transaction).
3. Issue the **real top-level `ROLLBACK`**: the manager rolls back through the PDO handle and resets the nesting level
   (`Transaction::resetAfterPdoRollback()`), never through `Database::rollback()` at the current level. At level 2 or
   higher (a file left a `beginTransaction()` open) `Database::rollback()` would send `ROLLBACK TO SAVEPOINT razy_sp_n`,
   a savepoint that no longer exists after step 1 (third review, L18; probe M2). Then **confirm** it: `ROLLBACK`
   returned without an error and `PDO::inTransaction()` is false.
4. Only then delete the record, with the conditions below.

**A run removes its own record only if ALL of these hold; anything else, or anything unclear, keeps the record,
makes the scope manual review, and never re-runs the file automatically (maintainer ruling):**

1. it holds **this round's runner lock** (`MigrationLock::isHeldBySession()`, read before the delete; a file can drop
   the lock with `pg_advisory_unlock_all()`, and then this condition fails);
2. it is the **same connection**: the PDO object is the one the manager opened and `pg_backend_pid()` equals the value
   remembered at step 1 (a transparent reconnect gives another pid, and then nothing is removed);
3. the witness savepoint `ROLLBACK TO` **succeeded**;
4. `txid_current()` **equals T0**;
5. the complete `ROLLBACK` is **confirmed successful** (step 3 above);
6. the record **matches this round exactly**: the delete is `DELETE ... WHERE scope = ? AND migration = ? AND
   direction = ? AND run_id = <this round's token> AND phase = 'started' AND atomic`, and it must affect exactly one
   row. Another round's token, another phase, or no row is "unclear": nothing is removed and the run reports manual
   review.

If a condition fails, throws, is unreadable or returns another value, the rollback is **not proven**. The handler
then rolls back whatever transaction is open, tries to set the record to `manual_review`, **deletes nothing**, and
rethrows the original exception with a "manual review" note. The `manual_review` write runs in its own short
transaction with `SET LOCAL lock_timeout`, a **configurable positive value, default 2 s** (maintainer ruling). It is its own
typed setting with its own name (proposed `manualReviewLockTimeout`), **not** the `lockTimeout` constructor argument of
`MigrationManager`, which is the runner-lock wait. It is documented in the dist config and `.env.example` with PR 2 and is
never a literal in code; zero and negative values are rejected, because `0` means "wait forever" to PostgreSQL. It is
applied with `SET LOCAL` inside this one write's own transaction, so it ends with that transaction: it is **not** a time
limit on the migration, on the file, or on the rest of the run. On timeout the write fails, the `started` record is
**kept** and a rerun is **blocked** (manual review). Reason (third review, L17): a
file that leaves a transaction **prepared** (`PREPARE TRANSACTION`, needs `max_prepared_transactions` above 0) keeps
the record row locked, and an unbounded write would wait for it (probe: `55P03` under a 500 ms timeout;
`testMechanismAPreparedTransactionHoldsTheRecordRow...`). If the write fails, the record stays `started`, which is
blocked the same way. If the connection is gone nothing is touched and the next run treats the record as manual
review (§4.4); the same holds when the process is alive but the connection is lost.

Checked on PostgreSQL 16.16 by hand-driven tests (`testMechanismTheSavepointWitnessProves...`, not the manager):

| What the file did after the marker, before the failure | `inTransaction()` | `txid_current()` read directly | `ROLLBACK TO` the witness | Proof holds | Record after a plain `ROLLBACK` | Later write committed |
|---|---|---|---|---|---|---|
| A. ordinary failing statement | true | `25P02` | ok, txid = T0 | **yes** | `started` | no |
| E. PHP exception, no SQL error | true | T0 | ok, txid = T0 | **yes** | `started` | no |
| B. raw `ROLLBACK`, write, raw `BEGIN`, failing statement | true | `25P02` | `3B001` | no | `started` | **yes** |
| B2. the same through public `rollback()` / `beginTransaction()` | true | `25P02` | `3B001` | no | `started` | **yes** |
| C. raw `COMMIT`, raw `BEGIN`, failing statement | true | `25P02` | `3B001` | no | `in_transaction` | work before `COMMIT` |
| D. raw `ROLLBACK`, write, failing statement (no `BEGIN`) | false | another txid | `25P01` | no | `started` | **yes** |
| G. raw `ROLLBACK`, write, `BEGIN`, a new savepoint of the same name, failing statement | true | `25P02` | ok, txid is not T0 | no | `started` | **yes** |
| H. the file releases `razy_rz_g1_witness` itself, then fails | true | `25P02` | `3B001` | no (false positive) | `started` | no |

Row H is deliberate: a file that releases the manager's savepoint cannot be told from one that ended the transaction,
so an ordinary failure of such a file is manual review. That costs one manual step and never a wrong re-run. The
second reviewer's wider probe (27 file behaviours, including `COMMIT AND CHAIN`, `ROLLBACK AND CHAIN`,
`PREPARE TRANSACTION` with and without `COMMIT PREPARED`, a lost connection and a `COMMIT` the server refused) treated
none of them wrongly as definite. Its false positives are H, `ROLLBACK AND CHAIN` and the refused `COMMIT`. This is
evidence for the design, **not a prototype of the manager**: the handler, its error mapping and the interaction with
`Database::transaction()` savepoint levels are PR 2 work, and the contract tests of §10 stay unrun against an
implementation.

**What the self-removal covers, precisely.** A run removes its own record only when all six conditions above hold
(rows A and E of the table): an SQL error or a PHP exception in a file whose transaction is, provably, still
the one the manager opened. It covers nothing else: not a boundary the manager did not see, not a lost connection, not
a declared non-transactional file, not any failure whose proof cannot be read.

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

The rule behind every row: **a ledger row with no record is applied, no ledger row and no record is pending, and
every record that a run left behind is manual review.** The only record a run removes is its own, in the same commit
as its ledger write, or after a rollback it saw definitely happen (§4.2). A later run, a status call and a crash
recovery never remove a record and never re-run its file; only the operator does, with `--resolve` (§4.5).
"Left behind" means: the runner lock of that scope is not held by the run that wrote it. While the lock is held,
status reads `running` (§6).

| Where the run ended | Ledger row | Record | Decision of the next run, under the runner lock |
|---|---|---|---|
| before step 1 | no | none | nothing happened; pending |
| atomic `up`, anywhere before `COMMIT`; error (SQL or PHP) with a live connection and a **proven** definite rollback (§4.2: savepoint proof) | no | none (removed by the failing run after the proof and the `ROLLBACK`) | pending; the file re-runs normally |
| atomic `up`, an SQL error or exception with a live connection, and the proof **fails or cannot be read** (a boundary the manager did not see, including raw `ROLLBACK`, a write, raw `BEGIN`, then a failing statement, and the same through the public API) | no | kept: `manual_review` (or `started`) | blocked, §4.5. Later writes may be committed; the run does not remove its record |
| atomic `up`, raw `COMMIT`, raw `BEGIN`, then a failing statement, process alive | no | kept: `in_transaction` (committed with the runaway commit) or `manual_review` | blocked, §4.5. The handler reads nothing it could mistake for intact and deletes nothing |
| atomic `up`, anywhere before `COMMIT`; **crash or lost connection** | no | `started` | **manual review.** The server probably rolled everything back, but a leftover `started` also covers a rollback the manager did not see followed by committed writes (R1). The manager cannot tell the two apart, so it does not run the file |
| atomic `up`, `COMMIT` outcome unknown (link died inside `COMMIT`), it did not commit | no | `started` | manual review, same as the row above |
| atomic `up`, `COMMIT` outcome unknown, it did commit | yes | none | applied; nothing to do |
| atomic `up`, a runaway `COMMIT`, process alive | no | `manual_review` (set in step 4) | blocked, §4.5 |
| atomic `up`, a runaway `COMMIT`, then a crash before step 4 | no | `in_transaction` | the marker committed with the runaway commit: blocked, §4.5 |
| atomic `up`, a bare `ROLLBACK` the manager did not see, then writes, process alive and connection alive | no | `manual_review` (set in step 4: `PDO::inTransaction()` is false) | blocked, §4.5. The later writes are committed |
| atomic `up`, the same, then a crash or lost connection before step 4 (**R1**) | no | `started` | manual review, like any leftover `started`. The record does not say that the writes were committed |
| declared non-transactional, any failure or crash after step 1 | no | `started`, `atomic = false` | blocked, §4.5 |
| declared, unknown outcome of the closing transaction of step 3, it committed | yes, and the record gone | none | applied. The ledger insert and the record delete are one commit |
| declared, same unknown outcome, it did not commit | no | `started`, `atomic = false` | blocked, §4.5 |
| atomic `down`, error with a live connection and a proven definite rollback (§4.2) | yes (unchanged) | none (removed after the proof and the `ROLLBACK`) | still applied; the next rollback runs it |
| atomic `down`, an error and the proof fails or cannot be read | yes | kept | blocked, §4.5 |
| atomic `down`, **crash or lost connection** | yes (unchanged) | `started`, `direction = down` | **manual review**, for the same reason as the `up` row: effects of `down()` may be partly committed if a boundary was ended unseen |
| atomic `down`, a runaway `COMMIT`, process alive | yes (not yet removed) | `manual_review`, `down` (step 4) | blocked, §4.5. The part of `down()` before the `COMMIT` is committed while the row still says applied |
| atomic `down`, a runaway `COMMIT`, then a crash before step 4 | yes (not yet removed) | `in_transaction`, `down` | blocked, §4.5. **The ledger row still exists here**, so the rule must not read "`in_transaction` with no ledger row" |
| atomic `down`, a bare `ROLLBACK` the manager did not see, then writes, then a crash (**R1**, `down`) | yes | `started`, `down` | manual review, like any leftover `started` |
| `down`, declared non-transactional, any failure after step 1 | yes (not yet removed) | `started`, `atomic = false`, `down` | blocked, §4.5 |

What this rule does and does not do (maintainer ruling on R1): **it prevents a wrongful automatic re-run, provided a
run removes its own record only on proof (§4.2). It does not infer what was committed, and it cannot.** An ordinary crash of an atomic run, where the server rolled everything
back and nothing is half-applied, also leaves `started` and also needs a manual check before the operator resolves
it. That is the price of not guessing: a crash during a deploy costs one `--resolve` step (risk R10), and the
manager will not offer to skip the check.

**Residual R1, stated rather than hidden. Not fixed by this proposal, not claimed fixed anywhere, and open after the
rule above.** Two routes lead to a rollback of the file's transaction that the manager did not issue:

1. a bare `ROLLBACK` through the raw PDO handle, which cannot be refused beforehand;
2. an unbalanced `$schema->getDatabase()->rollback()`, which is Razy's public API and can be refused beforehand
   (§4.1, proposed).

If, after that rollback, the file writes in autocommit and the connection or the process is lost before the witness
check of step 4 can run, the record reads `started`. If instead the file reopens a transaction and a statement
fails, the txid is unreadable and `inTransaction()` is true, so only the savepoint proof of §4.2 separates this from
an ordinary failure; where it fails the record is kept. A lost connection with the process alive gives the same result as
a dead process: the failure handler has no connection to read the witness from and touches nothing. With the
conservative rule this is manual review, so the file is not re-run. What stays open is information, not a decision:
the manager cannot tell the operator whether the later writes were committed, nor tell this state from an ordinary
crash. If the file reaches step 4 with the connection alive the witness catches both routes and says so
(`manual_review`, "transaction boundary ended"); if it fails earlier, §4.2's proof decides, and "not proven" keeps the
record.

**The R1 residuals, listed explicitly (all open, none fixed):**

1. after a lost run (crash, lost connection with the process alive), whether any work was committed, when the record
   reads `started` (`up` and `down`, atomic): the manager keeps the record and blocks, but cannot say what was
   committed and cannot tell this from an ordinary crash;
2. an unseen rollback, writes, a reopened transaction and a failing statement: the record is kept, with the same
   limit on information;
3. the public-API route until the §4.1 refusal is built;
4. a file that drops the runner lock itself (`pg_advisory_unlock_all()`): the lock is not defended; the run's record
   is kept and a second runner is refused;
5. a file that leaves a transaction prepared: the `manual_review` write is bounded by a lock timeout and may leave
   `started`;
6. `running` means "the lock is held", not "held by the run that wrote the record" (§6);
7. effects outside the transaction (§2.2).

A `COMMIT` that committed with its acknowledgement lost is not in this list: the ledger row decides it.

### 4.5 The manual-review state

**Block rule, one rule for both directions.** A scope is blocked, and `migrate()`, `rollback()` and `reset()` refuse
to start with a message that names the files and says "manual review", when it holds any of:

- a record in `manual_review`;
- **any committed record in `in_transaction`, `up` or `down`, with or without a ledger row**. A committed
  `in_transaction` record is never legitimate: the clean path deletes it in the same commit as the ledger write
  (step 5), so one that is visible to another session means a boundary ended under the manager;
- any record in `started` once the runner lock of the scope is not held by the run that wrote it (the conservative
  rule of §4.4);
- any record with `atomic = false`.

The block does not look at the ledger. There is no flag that skips it; `--force` keeps meaning "proceed despite
checksum drift" and does not touch it.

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
| PostgreSQL | `true`, **not overridable**: the method on `Driver\PostgreSQL` is `final` | contract §2 and the protocol of §4 apply. Verified on PostgreSQL 16 by the tests of §10. A subclass of the PostgreSQL driver cannot return `false`: that would be a global off switch in code, with no per-file declaration and no record, which §2.4 rules out. The only way to run a file non-atomically is the per-file declaration of §4.3 |
| MySQL / MariaDB | `false` | **No claim is made. Not verified: no MySQL or MariaDB server was available, and nothing in this proposal or its tests ran against either.** The vendors document that most DDL statements commit implicitly, which is why a wrapper is not attempted here. Behaviour is unchanged from today: no wrapper, no intent record, no `atomic` value. A later proposal needs its own run on each server |
| SQLite | `false` | **Not enabled in phase 1.** SQLite does support transactional DDL, so this is a scope decision, not a limit. Phase 1 leaves SQLite exactly as it behaves today (the characterisation test `testTodaySqliteIsAlsoNotAtomicAndStaysPending` pins it, and **it stays after PR 2**, §8): no wrapper, no intent record, no `atomic` value. Enabling it needs the §4 protocol proved against SQLite's own locking (its lock is a file lock, and the transaction-id witness has no SQLite equivalent), as a separate change |
| custom `Driver` subclass (not a PostgreSQL subclass) | `false` by default | one rule, the same as the refusal below: the protocol runs only when the real PDO is `pgsql` **and** the flag is `true`. A custom class may therefore opt in by overriding the flag, **but only over a real `pgsql` PDO** (for example a class that wraps the PostgreSQL driver and reports type `pgsql`); over any other PDO the same override is refused (phase 1 enables only PostgreSQL). Unchanged until a driver opts in. Opting in is a decision of the driver's author, never a way to turn atomicity off for PostgreSQL |

**The registry is a second route to the same switch (second and third review, N2 and N3), and the manager decides
from the ACTUAL PDO driver.** `Database::registerDriver()` accepts any `Driver` subclass for any type name, built-in
names included, so `registerDriver('pgsql', X::class)` with `X` extending the base `Driver` replaces the PostgreSQL
driver for the whole process with one whose flag is `false`, and the `final` method above is bypassed. The same works
under a **custom alias**: on today's code a base-`Driver` class registered under a custom name, whose `connect()` opens
a real `pgsql:` PDO and which reports type `pgsql`, ran a migration file non-atomically
(`testContractProposedTheManagerRefusesBeforeAnyFile...`, both data sets fail today). A refusal at registration time
(refuse re-registering a built-in name with a non-conforming class, "refusal 1") would not close the alias route and
changes framework API behaviour for no gain, so it is **not adopted** (maintainer ruling) and `registerDriver()` stays
as it is. What is adopted, **as a proposal, neither built nor verified**:

- **The manager decides from the real PDO driver name** (`PDO::getAttribute(PDO::ATTR_DRIVER_NAME)` of the adapter it
  will run on), for `migrate()`, `rollback()` and `reset()`, and **refuses before it runs any file**: before the
  runner lock is used for work, before `ensureTrackingTable()`, before any intent record. It refuses when
  - the PDO driver is `pgsql` and `supportsTransactionalDdl()` is `false`; or
  - the two **contradict**: the driver's `getType()` says `pgsql` and the PDO says another name, or the flag says
    `true` and the PDO is not `pgsql` (phase 1 enables only PostgreSQL; this is also what limits a custom driver's
    opt-in in the table above: it works only over a real `pgsql` PDO); or
  - it **cannot be confirmed**: no adapter, the attribute is unsupported, it throws or is not a string.
  The error names the cause ("the connection is PostgreSQL, the driver reports no transactional DDL; atomicity cannot
  be turned off"). It never falls back to applying files non-atomically.
- Registry compatibility is kept: custom type names stay registrable, and a driver that really is not PostgreSQL keeps
  working as today.

Tests: the contract test `testContractProposedTheManagerRefusesBeforeAnyFileWhenThePdoDriverIsPgsqlButTheCapabilityIsNot`
with **two data sets, the built-in name `pgsql` and a custom alias** (it restores the registry in `finally`), and PR 2
tests for the contradictory and the unconfirmable cases.

On a driver whose real PDO driver is **not** `pgsql` and whose flag is `false`, the manager **applies and rolls back files exactly as it does today**, so
`isTransactional()` is read but has no effect, there is no intent record and no `atomic` value, and the CLI prints
`[atomicity not enabled for this driver]` per module so nothing is presented as atomic. The status changes of PR 1 are
**not** per driver and are not "as today" on any driver: the read-only status paths (no `ensureTrackingTable()`),
the `state` and `atomic` keys, the exit codes of §7 (drift, manual review and indeterminate failure exit 1, `--check`
exits 2 for pending files) and the dropped `[OK]` line apply to every driver. On a driver without the capability
`state` is `applied` or `pending` only and `atomic` is `null`.

## 6. Locks, status and nesting

**Runner lock (RZ-MIGRATE-LOCK).** `MigrationLock::run()` refuses to start inside a caller transaction
(`requireAvailableAdapter`), acquires a session-level advisory lock, runs the manager's closure, then rolls back any
transaction still open and releases the lock (`runLocked`). The file transaction opens and closes inside that
closure, so the lock outlives every commit and rollback and is never held by a transaction. `runLocked`'s
rollback-before-unlock stays as a backstop and should not fire on the atomic path. `pg_advisory_xact_lock()` inside
`up()` is fine; a session-level `pg_advisory_lock()` is not undone by `ROLLBACK`, and `pg_advisory_unlock_all()` in a
file drops the runner lock itself (§2.2, R13).

**Which operation may write, and under which lock.**

| Operation | Writes | Lock |
|---|---|---|
| `migrate()`, `rollback()`, `reset()` | ledger, intent records the run itself owns, tracking-table DDL (`ensureTrackingTable()`); reads the block check of §4.5 and writes no leftover | the runner lock for the scope, held for the whole pass |
| `--resolve` | ledger and one record, one transaction | the runner lock, explicit module |
| `getStatus()`, `verifyChecksums()`, `getApplied()`, `getPending()`, CLI `--status` | **nothing** | none |

`--status` **never modifies a table without a lock, and in fact never modifies one at all.** The read paths no longer
call `ensureTrackingTable()`; a missing ledger, meta or attempts table reads as "empty" (every file pending, no
record), and the first locked run creates them. A transition of the intent record (the flip to `manual_review`, a
resolve; there is no auto-clear of a leftover) is a write and happens only inside the closure of `withRunnerLock()`: the code that writes records goes through one private method that asserts the lock is held by this
session, so a future caller cannot reach it from a status path. If the lock is held elsewhere the transition is
refused with the existing lock-timeout error and the record is untouched
(`testContractALeftoverRecordIsNeverClearedAutomaticallyAndReadsRunningOnlyWhileTheLockIsHeld`).

Status derives what it shows in memory, from reads only:

- a `started` record, atomic or not, `up` or `down`, while the runner lock of that scope is held by another session
  reads as `running`: a run is in flight. The probe is a read-only query on `pg_locks` for the advisory lock's two keys
  (`MigrationLock::postgresKeyPair()`), verified on PostgreSQL 16 including negative keys. The probe sees that the
  lock is held, not by whom: a second runner that is at that moment only reading the block (§4.5) also makes it read
  `running` for a moment;
- a `started` record with the lock **free** reads as `manual_review`, for every direction and mode: the run that wrote
  it is gone and the manager does not guess what it committed (§4.4);
- a `manual_review` record or any committed `in_transaction` record reads as `manual_review` whether or not the lock
  is held (such a record is never part of a healthy run, §4.5).

A healthy declared file that is still running (a long `CREATE INDEX CONCURRENTLY`) therefore reads `running` while the
lock is held, as an atomic file does, and `--status` exits 0 for it; the same file after a crash reads `manual_review`
and exits 1. `--status` never clears anything.

**The file's own transaction.**

| What `up()` does | Result |
|---|---|
| nothing special | runs inside the manager's transaction |
| a **balanced** `Database::beginTransaction()` ... `commit()` / `rollback()` pair, or `Database::transaction()` | nests as a savepoint (`Transaction` already does this); rolled back with the file |
| an **unbalanced** `Database::commit()` or `rollback()` (no `beginTransaction()` of the file's own before it) | not a savepoint: it takes the level below the manager's and ends the real transaction (`Transaction.php:91-139`). Refused before it takes effect by the pre-refusal of §4.1 (adopted by the maintainer ruling, proposal only, **not built**); until it exists it behaves as a runaway `COMMIT`, or as R1 for `rollback()` |
| `PDO::beginTransaction()` directly | **refused**: `DatabaseException` "opened its own transaction", before anything is committed or recorded |
| raw `COMMIT`, `ROLLBACK` or `BEGIN` through `raw()` | refused by the statement guard **before it is sent** (§4.1); the file rolls back with its earlier statements |
| the same through the raw PDO handle | cannot be refused beforehand. `COMMIT`: detected by the witness (§4.2) while the connection lives, the file is never recorded, and the committed marker makes a crash decidable (§4.4). `ROLLBACK`: caught by the step 4 witness if the file reaches step 4, kept by the §4.2 proof if a statement fails first; after a lost connection it is a leftover `started`, which is manual review (R1, §4.4) |

## 7. Status and exit codes

`getStatus()` rows gain keys (existing keys unchanged):

| Key | Values |
|---|---|
| `state` | `applied`, `pending`, `running`, `manual_review`. Checksum drift stays in `verifyChecksums()` as today and is rendered as `[DRIFT]` |
| `atomic` | `true`, `false`, or `null` (pending, a row written before this change, or a driver without the capability) |

Ledger gains one column, `atomic SMALLINT NULL` (`1` committed in one transaction, `0` declared non-transactional,
`NULL` unknown). There is no `state` column in the ledger: in-flight and blocked states live only in the intent
record, so `getAppliedWithChecksum()`, `getApplied()`, `getPending()` and `verifyChecksums()` need no filter.

`migrate <dist> --status` exit codes (**staged**, maintainer ruling):

| Exit | Meaning |
|---|---|
| 1 | checksum drift; a file in `manual_review` (including every leftover `started` record with the lock free, §6); an indeterminate failure (the database or a module's config cannot be read, the intent table cannot be read, the lock probe fails). **Highest priority** |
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
| N | Atomic by default on PostgreSQL. `Migration::isTransactional()` permanent. Intent record, manual-review state and the `--resolve` verbs. `--check` added; drift, manual review and indeterminate failure exit 1. `getStatus()` rows gain `state` and `atomic`; status paths no longer write. Raw `PDO::beginTransaction()` in a migration refused. Every leftover intent record is manual review (§4.4) **No global off switch of any kind: no flag, no setter, no config key** |
| later | nothing scheduled for the exit-code default (§7) |

Pull requests, each small and reviewed on its own; the first implementation is PR 2 and does not merge without
everything in it:

1. Read-only status paths (no `ensureTrackingTable()` on reads), the `state` and `atomic` keys, the CLI exit codes
   and `--check`, ledger column `atomic`. No behaviour change for applying files.
2. `Driver::supportsTransactionalDdl()` (`final` on the PostgreSQL driver), `Migration::isTransactional()`, the intent
   table, the statement guard, the refusal of an unbalanced public `commit()` / `rollback()` (§4.1, adopted by the
   maintainer ruling, legal nested savepoints keep working), the manager's refusal to run when the real PDO driver
   and the capability flag disagree (§5), the savepoint proof and the six removal conditions (§4.2), the
   transaction witness, `applyFile()` / `inFileTransaction()` on PostgreSQL for `up`, the
   manual-review block (read, never clear) and the `--resolve` verbs, the contract tests unskipped. **The three
   PostgreSQL `testToday*` characterisation tests are replaced by the matching contract tests in this implementation PR
   (they pin a defect and cannot stay green);** **`testTodaySqliteIsAlsoNotAtomicAndStaysPending`
   is kept**, because it is the guard that "not enabled" for SQLite stays true.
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
> recorded in `razy_migration_attempts` before it runs. **If any run is interrupted (a crash, a killed process, a lost
> database connection) or a migration ends its own transaction (even if it then opens another and fails), the file is not retried: the run stops with "manual
> review" until an operator states the file's end state with `migrate <dist> <module> --resolve=<file>:applied|not-applied`.
> This includes an ordinary crash where nothing was committed: Razy cannot tell it from a crash after committed work, so
> it does not guess, and a crash during a deploy now needs that one manual step.** **Known limit, not fixed:** a
> migration that ends the transaction with a bare `ROLLBACK` (raw PDO handle) and then writes can, if the connection
> is lost before Razy checks, leave committed work behind that the record does not show; the file is blocked for
> review, but nothing tells the operator whether the later writes were committed, so check the database. **A
> migration that opens its own transaction with `PDO::beginTransaction()` is refused; use
> `Database::beginTransaction()` or `Database::transaction()`, which nest as savepoints. A
> `Database::commit()` or `Database::rollback()` without its own `beginTransaction()` before it is refused too, and
> a connection that is PostgreSQL while its driver reports no transactional DDL is refused before any file runs.** `getStatus()` rows gain `state` and `atomic`, and `getStatus()`, `verifyChecksums()` and
> `migrate --status` no longer create or alter tables, on every driver. `migrate --status` exits 1 for drift, a file
> needing manual review or an indeterminate failure, and takes `--check` (exit 2 when files are pending); plain
> `--status` with pending files still exits 0. MySQL, MariaDB and SQLite apply and roll back files exactly as before
> (the status changes above still apply); atomicity is not enabled for them and was not verified on MySQL or MariaDB.

## 9. Implementation sketch (not the implementation)

All names are in `src/library/Razy/Database/MigrationManager.php` unless noted; line numbers are `f9a5319`.

| Function | Change |
|---|---|
| `migrate()` `:445` | under the lock, before the loop: `assertNoBlockingAttempts()`; refuse when a blocking record exists; in the loop replace `up()` + `recordMigration()` with `applyFile($name, $batch, $path, $migration)` |
| `assertNoBlockingAttempts()` *(new)* | the block rule of §4.5 for this scope, only called with the lock held (asserted); **reads, never deletes**: any leftover record refuses the run with the files named |
| `applyFile()` *(new)* | `supportsTransactionalDdl() && isTransactional()` → `inFileTransaction()`; declared non-transactional → the direct path of §4.3; other drivers → today's code |
| `inFileTransaction()` *(new)* | steps 1-6 of §4.2: record, `Database::beginTransaction()` (so savepoints and `SchemaBuilder::run()`'s `inTransaction()` check keep working), marker, run, witness, ledger write plus record delete, `commit()`; on `Throwable`, the savepoint proof of §4.2 first, then `ROLLBACK` only when the proof holds, `clearStatementPool()`, delete the record only after a proven and returned `ROLLBACK`; an unproven failure rolls back what is open, tries `manual_review`, deletes nothing; map `PDOException` "already an active transaction", `25001`, `2D000` to named refusals |
| `StatementGuard` *(new, one concern, small)* | first-keyword scan of §4.1, applied on the `SchemaBuilder::raw()` and `Database` statement path for the duration of a file |
| `rollbackMigrations()` `:675` | PR 3: the same machinery with `direction = down`; a file missing on disk keeps today's behaviour (row removed only) |
| `ensureTrackingTable()` `:185` | called **only** from locked paths; creates the attempts table; `ADD COLUMN IF NOT EXISTS atomic` on PostgreSQL, tolerant duplicate-column handling elsewhere |
| `getStatus()` `:590`, `verifyChecksums()` `:361`, `getApplied()` `:318` | no `ensureTrackingTable()`; a missing table reads as empty; `getStatus()` adds `state`, `atomic` and the in-memory derivation of §6 |
| `resolveAttempt()` *(new)* | the two end states of §4.5, under the lock |
| `Migration.php` | `isTransactional(): bool` returning `true` |
| `MigrationManager.php` capability check *(new)* | the refusal of §5: before any work, compare the adapter's `PDO::ATTR_DRIVER_NAME` with `getType()` and `supportsTransactionalDdl()`; refuse on `pgsql` with a false flag, on a contradiction, or when the name cannot be confirmed. `registerDriver()` is not changed |
| `Driver.php` | `supportsTransactionalDdl(): bool` returning `false`; `Driver/PostgreSQL.php` overrides it as **`final`** returning `true`, so a subclass of that driver cannot switch atomicity off (§5) |
| `Transaction.php` | PR 2 (refusal of §4.1, adopted by the maintainer ruling): an internal floor set by the manager while a file runs; `commit()` / `rollback()` that would take the level below it throw `TransactionException` |
| `MigrationLock.php` | an `isHeldBySession()` check for the assertion above; no other change |
| `src/system/terminal/migrate.inc.php` `:192` | `$renderStatus` returns drift, manual-review and pending counts (every leftover `started` with the lock free counts as manual review); exit codes of §7; `--check`, `--resolve`; `[atomicity not enabled for this driver]` line; drop the `[OK]` line in status mode |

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

The 37 contract test cases of this revision (36 test methods; the registry-route test runs with two data sets) are the
33 cases of revision 4, minus the one test that was replaced in revision 5 (the registry route, now the PDO-driver
refusal, 2 cases), plus three new methods (a refused `COMMIT`, condition 6, the legal nested savepoints). No other
existing contract test body changed in revision 5; revision 6 only rewrites the condition-6 test in place (a committed
other-round token, see §10). They have **not** been run against an implementation; they were run only against the current code, where each fails on a
`CONTRACT:` assertion or on "was expected to fail" (§10). That they pass against a correct implementation is
unverified until PR 2. Revisions 3 to 6 added no prototype either. The mechanisms they rely on were checked on
PostgreSQL 16 by hand-driven tests in the normal suite (§10, "Mechanism tests"), including the savepoint proof of §4.2
for eight failure cases: an unbalanced public `Database::rollback()` and a
raw `ROLLBACK` both end the transaction and leave a rolled-back marker (`started`) with later writes committed; an
unbalanced public `Database::commit()` commits the marker (`in_transaction`).

### Risks

| # | Risk | Mitigation |
|---|---|---|
| R1 | **Open, contained, not fixed.** A transaction boundary the guard cannot see. `COMMIT` (raw handle, or an unbalanced public `Database::commit()`): the work before it is committed; detected when step 4 is reached and decidable after a crash through the committed marker. `ROLLBACK` (raw handle, or an unbalanced public `Database::rollback()`) followed by committed writes and then (a) a lost connection or process before the witness runs, or (b) a reopened transaction (`BEGIN`) and a failing statement, where the txid is unreadable and `inTransaction()` is true: the record reads `started`, which is also what an ordinary crash or an ordinary failure leaves (§4.2, §4.4) | statement guard, transaction-id witness, savepoint proof of a definite rollback (a run removes its own record only on that proof, never on `inTransaction()` or the txid alone), independent record, **every leftover `started` is manual review and never re-run automatically** (maintainer ruling), refusal of the public route proposed in §4.1, the limit named in the changelog draft (§8). What is **not** mitigated: the manager cannot say what was committed, and cannot tell this state from an ordinary crash, so the operator verifies |
| R2 | Authors whose files catch a failed statement and carry on | PostgreSQL aborts the transaction (`25P02`); document the savepoint pattern (§3) |
| R3 | Lock duration: a long file holds its locks to commit | document; split backfills; consider `SET LOCAL lock_timeout` per file later |
| R4 | Statement pool and plan cache after a rolled-back DDL | `clearStatementPool()` after a rollback, as `migrate()` already does before the loop |
| R5 | `--status` used to run DDL without the lock (the self-heal of `ensureTrackingTable()`), and two processes could both add columns | removed: status paths never write (§6); `ensureTrackingTable()` runs under the lock only; `ADD COLUMN IF NOT EXISTS` stays as defence in depth |
| R6 | Legacy ledger rows were written non-atomically and cannot be classified | `atomic` is `NULL`, shown as unknown, never as atomic |
| R7 | Existing third-party files with `CONCURRENTLY` or `VACUUM` start failing after the upgrade | the `25001` mapping names the file and the fix; nothing is recorded; changelog says check before upgrading; the lint is a follow-up |
| R8 | An author who relied on "partial progress survives a failure" (resumable backfills) | declare `isTransactional(): false`; the record makes the resume an explicit operator step |
| R9 | `Database` and `Transaction` track the nesting level themselves | always go through `Database::beginTransaction()`; reset with `resetAfterPdoRollback` if PDO's state diverges (asserted by `testContractADirectPdoCommitIsDetected...`) |
| R10 | A blocked scope is an outage for that module's deploys. Under the conservative rule it also follows an **ordinary crash** where nothing was committed | the block is by design; PR 2 ships the `--resolve` verbs with it; status says which files and why. The cost is one explicit `--resolve=<file>:not-applied` after the operator has looked, never a silent re-run |
| R11 | An extra autocommit write per file (record) and an extra read (`txid_current()`) | measured to be negligible next to the DDL; the record also makes `running` observable |
| R12 | `pg_locks` probe for `running` needs read access to `pg_locks` (granted to every role by default) | if the probe fails, status reports an indeterminate failure (exit 1), never a guess |
| R13 | A file drops the session-level runner lock (`pg_advisory_unlock_all()`), a rollback does not restore it, and a second runner could start | the run no longer holds its lock, so it keeps its record (§4.2 condition 1); the second runner is refused by the block (§4.5). The lock is not defended; PR 2 may also re-check `isHeldBySession()` at step 4 |
| R14 | The savepoint proof has false positives: a file that releases the witness savepoint, `ROLLBACK AND CHAIN`, a `COMMIT` the server refused | manual review, one `--resolve` step, never a wrong re-run (§4.2) |

## 10. Test plan

Safety first. `MigrationAtomicityTest` and `tests/repro/migration-status-exit.sh` run **only** in a database they
create for the run and drop at the end:

- the database is named `rzg1_<16 hex>`, generated from a CSPRNG; the tools refuse to run when that name already
  exists, when `current_database()` is not that name, or when an object named like a fixture (`razy_migrations`,
  `razy_migration_attempts`, `rz_demo_a`, `rz_demo_b`) is already in it. They abort; they never drop to make room;
- the only drop is `DROP DATABASE` of a name that matches the generated pattern, after the tool created it. There is
  no fixed-name `DROP` or `DELETE`. `DROP DATABASE ... WITH (FORCE)` needs **PostgreSQL 13 or later**; both tools check
  `server_version_num` before they create anything (the PHPUnit class skips, the script exits 2);
- the pre-existing database in `RAZY_TEST_PGSQL_DB` is connected to only to run `CREATE DATABASE` / `DROP DATABASE`.
  The role needs `CREATEDB`; without it the PHPUnit class skips and the script exits 2 with a message;
- configuration is read with strict patterns (host, port, user, database name) and a value that does not match is
  refused without being printed. The script passes values over stdin to a JSON data file read by a static config. **No
  value, and no SQL, is part of shell-generated PHP source: the migration files of the script are fixed quoted
  heredocs**;
- messages never carry host, port, user, password or DSN: `Database::connectWithDriver()` already swallows driver
  exceptions, the PHPUnit helpers fail with a fixed text (including the check that the connection is the isolated
  database, which is a boolean assertion so that PHPUnit does not print the actual name), the script's `psql` errors
  are discarded and its CLI output is whitelisted line by line.

Runs (all on PostgreSQL 16, throwaway server):

| Run | Command | Expected |
|---|---|---|
| normal suite | `RAZY_TEST_PGSQL_HOST=... vendor/bin/phpunit tests/MigrationAtomicityTest.php` | the 4 `testToday*` and the 15 mechanism tests pass (the prepared-transaction test skips on a server with `max_prepared_transactions = 0`, the default), the 37 contract tests skip |
| opt-in contract | `RAZY_RZ_G1_CONTRACT=1 ... phpunit tests/MigrationAtomicityTest.php` | **37 expected failures** on the current code, each on a `CONTRACT:` assertion or "was expected to fail"; 0 after PR 2 |
| CLI script, observation | `RAZY_PHAR=... RAZY_TEST_PGSQL_HOST=... tests/repro/migration-status-exit.sh` | prints, exits 0 |
| CLI script, contract | the same with `RAZY_RZ_G1_CONTRACT=1` | **5 expected failures** today (`CONTRACT FAILED` lines), exit 1; none after PR 2 |
| migration area | `MigrationLockTest`, `MigrationTest`, `MigrationGovernanceTest`, `MigrateCommandTest` | green, unchanged |

Mechanism tests (normal suite, pass today). They drive §4.2 steps 1-2 by hand with Razy's public API and assert what
is true **today** about the residual, and what PostgreSQL does for the proposed savepoint proof. **They are not evidence that R1 is fixed, and they must be changed on purpose by
any change that lets the manager tell R1 from an ordinary crash:**

| Test | What it pins |
|---|---|
| `testKnownResidualR1ARawRollbackThenAWriteThenALostConnectionLeavesStartedWithCommittedWork` | raw `ROLLBACK`, then an autocommit write, then a lost connection: the record reads `started` and the write is committed |
| `testKnownResidualR1BAnUnbalancedPublicRollbackThenAWriteThenALostConnectionLeavesTheSameRecord` | the same through the public `Database::rollback()`: it ends the real transaction (`PDO::inTransaction()` false), same record, same committed write |
| `testKnownResidualR1CAnOrdinaryCrashLeavesTheSameRecordAsR1` | a crash with nothing committed leaves the identical record: the record alone cannot tell the two apart |
| `testMechanismAnUnbalancedPublicCommitCommitsTheInTransactionMarker` | the unbalanced public `commit()` commits the marker (`in_transaction`); this is the decidable half, not a residual |
| `testMechanismAPreparedTransactionHoldsTheRecordRowSoTheManualReviewWriteNeedsALockTimeout` | a file that leaves a transaction prepared locks the record row: the `manual_review` write fails with `55P03` under a lock timeout and the record stays `started` (skipped when `max_prepared_transactions` is 0) |
| `testMechanismAFileCanDropTheRunnerLockWithAdvisoryUnlockAllAndARollbackDoesNotRestoreIt` | residual: `pg_advisory_unlock_all()` in a file drops the session-level runner lock and a rollback does not restore it |
| `testKnownResidualR1DAFailedStatementHidesTheTxidSoAnUnseenRollbackLooksLikeAnOrdinaryFailure` | **N1, today's behaviour:** after a failed statement the txid is unreadable (`25P02`) and `inTransaction()` is true, so an ordinary failure and "raw `ROLLBACK`, write, raw `BEGIN`, failing statement" look identical and leave the same record, while the second one's write is committed |
| `testMechanismTheSavepointWitnessProvesOnlyAnIntactBoundaryAfterAFailedStatement` (8 data sets A, E, B, B2, C, D, G, H) | the proof of §4.2 holds only for the ordinary failure and the PHP exception, and fails for every case that ended the transaction (table in §4.2). A probe of PostgreSQL, **not** of the manager |

Contract tests and the clause each pins (37):

| Contract clause | Tests |
|---|---|
| §2.1, §2.2 all or nothing; complete rollback = plain pending | `AFailingSecondStatement...`, `ALedgerWriteFailure...`, `AFailingDown...`, `ALedgerDeleteFailure...`, `EarlierFilesStayApplied...`, `AnUncommittedFileIsInvisible...`, `ABalancedInnerTransaction...` |
| §4.1 refused beforehand | `ATransactionControlStatementIsRefusedBeforeItIsSent`, `AFileThatOpensItsOwnPdoTransaction...`, `AnUndeclaredNonTransactionalStatement...` |
| §4.1 public-API route, **proposed** refusal (a maintainer who rejects the refusal replaces these two by the alive-witness cases below) | `ProposedAnUnbalancedPublicCommitIsRefused...`, `ProposedAnUnbalancedPublicRollbackIsRefused...` |
| §4.2 independent record, committed before the work, removed with the ledger row | `AnIntentRecordIsCommittedBeforeTheFileRuns...` |
| §4.2 witness: runaway `COMMIT`, `COMMIT; BEGIN`, raw `ROLLBACK` (connection alive) | `ADirectPdoCommitIsDetected...`, `ACommitThatReopensATransactionIsStillDetected`, `ARawRollbackThenAWriteIsDetectedWhileTheConnectionLives` |
| §4.3 declared file visible, recorded before it runs | `ADeclaredNonTransactionalFileRunsOutside...` |
| §4.4 `up`, connection lost: atomic (blocked, not re-run), declared, after a runaway commit, during `COMMIT`, after a raw `ROLLBACK` plus a write (R1, **still open**: blocked, not diagnosed) | `ALostConnectionDuringAnAtomicFileIsManualReview...`, `...DeclaredNonTransactionalFileRequiresManualReview`, `ALostConnectionAfterARunawayCommit...`, `AConnectionLostDuringCommitWithNoLedgerRow...`, `ARawRollbackThenAWriteThenALostConnectionIsBlocked...` |
| §4.2 the discriminating pair (N1): an ordinary failing statement leaves no record and a plain pending file; raw `ROLLBACK`, write, raw `BEGIN`, failing statement keeps the record (manual review, not re-runnable); the same with raw `COMMIT`; the same through the public API (holds with or without the §4.1 refusal) | `AnOrdinaryFailingStatementLeavesNoRecord...`, `AnUnseenRollbackAReopenedTransactionAndAFailingStatementKeepTheRecord...`, `ARawCommitAReopenedTransactionAndAFailingStatementKeepTheRecord...`, `AnUnbalancedPublicRollbackAReopenedTransaction...NeverLeaveACommittedWriteUnderAPlainPendingFile` |
| §5 the manager decides from the real PDO driver (N2, N3), **proposed**: two data sets, the built-in name and a custom alias | `ProposedTheManagerRefusesBeforeAnyFileWhenThePdoDriverIsPgsqlButTheCapabilityIsNot` |
| §4.1 the pre-refusal keeps legal nested savepoints and a caught failure working, **proposed** | `ProposedTheRefusalKeepsLegalNestedSavepointsAndACaughtFailureWorking` |
| §4.2 condition 6: a record that does not match this round exactly is never self-removed. The other round's token is COMMITTED before step 2 by a `BEFORE INSERT` trigger on the intent table, installed after `ensureTrackingTable()` (an UPDATE from inside the file is rolled back with the transaction, and a peer UPDATE fails with `55P03` while the manager holds the row). Today it fails on the first assertion, that the intent table exists, because the table is implementation work | `ARecordThatDoesNotMatchThisRoundExactlyIsNeverSelfRemoved` |
| §2.2 / §4.2: a `COMMIT` the server refused is manual review (proof cannot hold) | `ACommitTheServerRefusedIsManualReviewBecauseTheProofCannotHold` |
| §4.4 `down`: connection lost (blocked), declared, runaway `COMMIT` alive, runaway `COMMIT` then a crash with the ledger row still present | `ALostConnectionDuringDownIsManualReview...`, `AnInterruptedNonTransactionalDown...`, `ADirectPdoCommitDuringDown...`, `ALostConnectionAfterARunawayCommitDuringDown...` |
| §4.5 block until resolved; any committed `in_transaction` blocks in both directions | the `manual review` assertions of the tests above |
| §6 status writes nothing; a leftover is never cleared; `running` only while the lock is held | `StatusNeverModifiesTheDatabase`, `ALeftoverRecordIsNeverClearedAutomaticallyAndReadsRunningOnlyWhileTheLockIsHeld` |
| §7 exit codes | CLI script scenarios 1 (pending: plain 0, `--check` exactly 2, apply non-zero), 2 (manual review: 1), 3 (drift plus pending: 1) |

Tests added with the PRs, not yet written (they need the implementation): the `--resolve` verbs (all four end states,
refusal without an explicit module, refusal while the lock is held); **a known-limit test for R1 against the manager
(PR 2), named as a limit and asserting that raw `ROLLBACK`, a write and a lost connection give the same record, the
same `manual_review` status and the same message as an ordinary crash, so that no later change can report R1 as
closed without changing it**; the statement guard against a table of statements (comments, quotes, dollar-quoted
bodies, multi-statement strings); `getStatus()` on a driver without the capability (unchanged apply behaviour, status
keys of §5, no attempts table); a driver-double test that a subclass of the PostgreSQL driver cannot override
`supportsTransactionalDdl()`; a test that the manager refuses to run when the real PDO driver is `pgsql` and the
resolved driver reports no transactional DDL (refusal 2 of §5); the savepoint proof inside the manager (all eight
cases of the §4.2 table, plus `Database::transaction()` nesting levels, which the hand-driven probe did not cover).

Known gaps in the plan: a `COMMIT` that committed on the server while its acknowledgement was lost cannot be forced
deterministically; it is covered by the decision table (ledger row present and no record), and the opposite outcome by
`AConnectionLostDuringCommit...`. A crash of the PHP process itself (as opposed to a killed backend) is simulated by
ending the backend from a peer session; the proposal treats both the same, because the failure handler touches
nothing once it has no connection. Nothing ran on MySQL, MariaDB or SQLite beyond the SQLite characterisation test.

**CI requirement for the implementation PR (L11; not done here, no workflow is touched in this PR).** The PostgreSQL job
of the project's workflow filters its test run by class name
(`ParameterBindingTest|SchemaPostgresLiveTest|DatabaseReconnectTest|MigrationLockTest`), so `MigrationAtomicityTest`
does not run against a server in CI today and its three PostgreSQL characterisation tests and 15 mechanism tests skip
there (the SQLite pin runs). The implementation PR must:

1. add `MigrationAtomicityTest` to that filter;
2. add a step that proves the class is **collected** and actually ran: for example
   `phpunit --list-tests --filter MigrationAtomicityTest` must list the expected number of tests, and the JUnit log of
   the live run must show them executed, not skipped, with the contract tests the only skips;
3. list the **normal suite** (contract tests skipped, green) and the **opt-in contract run**
   (`RAZY_RZ_G1_CONTRACT=1`) separately. Before the implementation the contract run is red by design and is a manual
   run, not a CI gate; after the implementation it is a required job and must be green;
4. start the job's PostgreSQL with `max_prepared_transactions` above 0 so the prepared-transaction mechanism test is not
   silently skipped.

## 11. Open decisions

1. The shape of the `--resolve` verbs (§4.5): `applied` / `not-applied` as end states, or two verbs
   (`--mark-applied`, `--discard`). Needed before PR 2.
2. Whether a blocked scope should still allow `rollback()` of **earlier, unrelated** files. Recommended: no (the
   block is per scope; the operator resolves first).
3. Whether the record should also be written on a separate connection. Recommended: no. The runner holds no
   transaction when it writes it, a second connection adds no crash safety, and it adds a connection per run.
4. **Decided (maintainer ruling): adopt** the pre-refusal of an unbalanced public `Database::commit()` / `rollback()`
   while a file runs (§4.1), with legal nested savepoints kept working. Still a proposal: nothing is built, and it needs a
   change inside `Transaction` that PR 2 must prove (a floor on the level, no public API change).
5. **Decided (maintainer ruling): the manager decides from the actual PDO driver** and refuses before any file (§5);
   `registerDriver()` is not changed (refusal 1 is not adopted). Open: whether a custom `Driver` subclass may opt in to
   the protocol by overriding `supportsTransactionalDdl()`. Kept in this text, as **one rule** (§5): the protocol runs
   only when the real PDO is `pgsql` and the flag is `true`, so an opt-in works only for a custom class over a real
   `pgsql` PDO and is refused over any other PDO; the alternative is a fixed driver list.
6. **Decided (maintainer ruling): a run removes its own record only when all six conditions of §4.2 hold**; anything
   unclear keeps the record, makes the scope manual review and never re-runs automatically. Open, for the maintainer:
   the stricter alternative (no self-removal at all, every in-process failure needs `--resolve`).
7. **The `lock_timeout` of the `manual_review` write (§4.2).** Maintainer ruling: a configurable positive value, default
   **2 s**, applied with `SET LOCAL` inside that write's own transaction only (not a limit on the migration); on
   timeout the `started` record is kept and a rerun is blocked. Open: the number. 2 s is a proposal, not a measured
   figure: the probe only showed that 500 ms is enough to see `55P03` on a prepared transaction on one local server.
   It needs a maintainer decision (and a name for the setting; `manualReviewLockTimeout` is proposed) before PR 2.

Decided by the maintainer and now in the text: staged exit codes (§7), SQLite not enabled in phase 1 (§5), no global
switch (§2.4, §8), runaway boundaries handled in the first implementation (§4, §8), every leftover `started` record is
manual review once the lock is gone (§4.4, R1).

## 12. Out of scope

Choosing between migration histories, refusing a foreign history in the same database, and anything about a specific
application. This proposal changes how one file is applied and recorded, nothing about which files are chosen.
