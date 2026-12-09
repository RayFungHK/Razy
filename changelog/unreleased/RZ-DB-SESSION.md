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

Now each connected instance has its own session, closed when the instance is released.

## What to do before you upgrade
Find every place where one component works inside a transaction that another one opened.

- **The component is handed the caller's `Database` or PDO, or both resolve the same registered name** with
  `Database::getSharedInstance($name)` (or the deprecated `getInstance($name)`): nothing changes. Writes and
  `SAVEPOINT` scopes stay in the caller's transaction.
- **Each opens its own** (different names, or separate `fromUrl()` / `new Database()` calls, even with the same name):
  the second one is now outside the transaction. It does not see uncommitted rows, its writes survive the caller's
  rollback, and it can wait for ever on a row the caller has locked. Use one instance in both:

  ```php
  $db = Database::getSharedInstance('main') ?? Database::fromUrl($url, 'main');
  ```

- **You cannot change that yet, or you need the saved connect time:** opt in to the old behaviour on **each** of these
  connections:

  ```php
  Database::fromUrl($url, 'main', persistent: true);
  $db->connectWithDriver('pgsql', ['persistent' => true] + $config);
  ```

  Every effect listed above comes back with it, for these connections.
  The deprecated `Database::connect()` has no opt-in; use `connectWithDriver()`.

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

## Not covered
- In worker mode an instance kept in the registry or a static property still lives across requests with its session.
  End every transaction, or call `Database::resetInstances()` between requests.
