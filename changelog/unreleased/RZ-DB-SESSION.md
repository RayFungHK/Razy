# RZ-DB-SESSION: one server session per Database instance

## Security, behaviour change: connections are no longer persistent by default
The MySQL and PostgreSQL drivers opened every connection with `PDO::ATTR_PERSISTENT`. All `Database` instances in a PHP
process with the same DSN and credentials were therefore one server session:

- one instance's `BEGIN`, `COMMIT` or `ROLLBACK` acted on another's open transaction, and releasing one instance rolled
  that transaction back;
- on PostgreSQL, an instance that connected while another's transaction was in the failed state rolled it back, and the
  other's next writes were committed one by one;
- `SET` values, temporary tables and session advisory locks were shared, so a lock did not exclude the other instance;
- settings, temporary tables and session locks reached the next request of that process. An open transaction did not:
  PDO rolls it back when the request ends.

Now each connected instance has its own session. It closes when the instance and the statements, queries and models made
from it are released.

## What to do before you upgrade
Find every place where one component works inside a transaction that another one opened. Search for
`Database::fromUrl(`, `new Database(`, `connectWithDriver(`, `->connect(` and `ModuleDatabaseConnector::connect(`, and check
each one that can run while another instance's transaction is open.

- **The component is handed the caller's `Database` or PDO, or both resolve the same registered name** with
  `Database::getSharedInstance($name)` (or the deprecated `getInstance($name)`): nothing changes. Writes and
  `SAVEPOINT` scopes stay in the caller's transaction.
- **Each opens its own** (different names, or separate `fromUrl()` / `new Database()` calls, even with the same name):
  the second one is now outside the transaction. Use one instance in both:

  ```php
  $db = Database::getSharedInstance('main') ?? Database::fromUrl($url, 'main');
  ```

- **You call `razymod/permissions` inside a transaction:** the module opens its own instance for each service call. With
  the caller's DSN it used to read the caller's uncommitted rows and write inside the transaction; now it does neither.
  Call it after the commit, or opt in on both sides.

- **You cannot change that yet, or you need the saved connect time:** opt in to the old behaviour on **each** of these
  connections:

  ```php
  Database::fromUrl($url, 'main', persistent: true);
  $db->connectWithDriver('pgsql', ['persistent' => true] + $config);
  ```

  This is a way to upgrade in steps, not a safe end state: every effect listed above comes back for these connections.
  A persistent MySQL instance that reconnects after a lost link continues on a link of its own, outside the shared session.
  The deprecated `Database::connect()` has no opt-in; use `connectWithDriver()`.

### Symptoms of a place you missed
- A foreign-key or "not found" error about a row the caller has just written.
- Rows that are still there after the caller rolled back.
- A request that waits for a row the caller has locked: on PostgreSQL without end unless `lock_timeout` is set, on MySQL
  error 1205 after `innodb_lock_wait_timeout` (50 s by default).

## Cost
- One connect per instance per request outside worker mode (TCP, TLS and authentication) instead of one per process.
  If that matters, put a pooler in front of the server or opt in.
- More open connections: count one per instance and process, and check the server's connection limit.
- `razymod/permissions` opens an instance per service call. Its `'connection'` config takes `'persistent' => true`.

## Added
- `'persistent'` (bool) in the `connectWithDriver()` config for `mysql` and `pgsql`. Only a boolean counts.
- `Database::fromUrl(string $url, string $name = 'main', bool $persistent = false)`.

## Changed
- `getConnectionOptions()` of both drivers returns `PDO::ATTR_PERSISTENT => false`. A custom driver that sets its own value
  keeps it.
- A `Statement` no longer forms a reference cycle, so a released instance closes at once and not when PHP's cycle collector
  runs. `Statement::getExecutor()` and `getResultSet()` return a new object for each call, on the same statement and state.
  A builder plugin from `Statement::builder()`, and a `clone` of a `Statement`, do not keep the original statement alive:
  hold it while you use them.

## Not covered
- **On MySQL, `Database::execute()` can run a statement again outside its transaction**, as before this change. It takes an
  error message that contains `2006` or `2013`, for example a duplicate key with that value, for a lost connection. It then
  reconnects and retries, and the retried statement is committed on its own. On SQLite the same mistake moves the instance to
  an empty in-memory database. On PostgreSQL the reconnect fails and the caller gets the error. Fixed separately: RZ-DB-RETRY.
- In worker mode an instance kept in the registry or a static property still lives across requests with its session.
  End every transaction, or call `Database::resetInstances()` between requests.
