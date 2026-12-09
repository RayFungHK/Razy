# RZ-DB-RETRY: a statement is never retried outside its transaction

## Data integrity, behaviour change: no reconnect inside a transaction
`Database::execute()` reconnects and runs a statement again when the link to the server is lost. It did so inside an open
transaction too, and it took any error message that contained `2006` or `2013` for a lost link. What that did depends on
the driver:

| Driver | Trigger inside a transaction | Effect before this change |
|---|---|---|
| MySQL / MariaDB | a lost link, or an error that quotes the number, such as `Duplicate entry '2013'` | The earlier writes were lost, the retried statement was committed on its own, and the caller got **no error** from it. A later `rollback()` threw "no active transaction". Same database. |
| SQLite (file) | an error that names the number, such as a constraint on a table `t_2013` | The instance moved to an **empty in-memory database**. The transaction was lost, the caller got "no such table", and later statements went to the empty database. Nothing was replayed into the file. |
| PostgreSQL | an error that quotes the number | No replay and no other database: the reconnect failed, and the caller got the original error with the transaction intact. Only the driver's `isConnected()` turned false. A lost link was reported and not retried. |

Now:

- inside a transaction, whether begun through `Database` or on its PDO, `execute()` never reconnects. The caller gets the error;
- a lost link is recognised by the driver's error code: 2006 and 2013 on MySQL. PostgreSQL and SQLite never retry;
- outside a transaction, MySQL still reconnects and retries once.

## What you may notice
- **After a lost link inside a transaction** every later statement fails too, until you end the transaction. `rollback()` or
  `commit()` throws a `TransactionException`, because the server is gone, and the next statement, `beginTransaction()` or `transaction()` reconnects. Run the whole
  transaction again. Inside `Database::transaction()` the exception you get is that `TransactionException`. If it was
  `commit()` that failed, the server may already have committed: check before you run the transaction again.
- **A transaction begun on the PDO itself** does not recover on that instance: connect again, or call
  `Database::resetInstances()`.
- **After a `commit()` refused on a live link** (a deferred constraint, a Galera conflict) PDO may still hold the
  transaction: later statements run inside it and `beginTransaction()` fails. Call `getDBAdapter()->rollBack()`. If the
  link is lost before that, the instance does not recover: connect again. Before this change the next statement reconnected.
- **A persistent instance (`'persistent' => true`) that shares the lost link** with another instance's transaction does
  not recover either: connect it again.
- **In worker mode** an instance whose transaction was never ended keeps failing in later requests. End the transaction
  in a `finally`, or call `Database::resetInstances()` between requests.
- **A custom driver** gets no retry unless it overrides `isConnectionLoss()`.

## Added
- `Driver::isConnectionLoss(PDOException $e): bool`, false by default. Decide by `errorInfo[1]`, not by the message.

## Changed
- The PostgreSQL and SQLite drivers record their connection config, so `reconnect()` goes back to the same database.
  `Driver::reconnect()` returns false when no config was recorded; it used to connect to the driver's defaults.

## Not covered
- After error 2013 the server may already have run the statement. Outside a transaction the retry can then run a write
  twice, as before. Put a write that must not happen twice in a transaction.
- A reconnect outside a transaction does not restore `SET` values, temporary tables or session locks.
