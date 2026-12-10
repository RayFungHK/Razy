<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 *
 * @license MIT
 */

namespace Razy;

use Exception;
use PDO;
use PDOException;
use Razy\Contract\DatabaseInterface;
use Razy\Database\Driver;
use Razy\Database\Driver\MySQL;
use Razy\Database\Driver\PostgreSQL;
use Razy\Database\Driver\SQLite;
use Razy\Database\ParameterBinder;
use Razy\Database\Query;
use Razy\Database\Statement;
use Razy\Database\StatementPool;
use Razy\Database\Transaction;
use Razy\Exception\ConfigurationException;
use Razy\Exception\ConnectionException;
use Razy\Exception\QueryException;
use Razy\Exception\TransactionException;
use Razy\Util\StringUtil;
use Throwable;

/**
 * Class Database.
 *
 * Provides a unified database abstraction layer supporting multiple drivers (MySQL,
 * PostgreSQL, SQLite). Manages named connection instances, SQL statement preparation
 * and execution, query history tracking, and table prefix management.
 *
 * @class Database
 */
class Database implements DatabaseInterface
{
    /** @var string Driver type constant for MySQL/MariaDB */
    public const DRIVER_MYSQL = 'mysql';

    /** @var string Driver type constant for PostgreSQL */
    public const DRIVER_PGSQL = 'pgsql';

    /** @var string Driver type constant for SQLite */
    public const DRIVER_SQLITE = 'sqlite';

    /** @var int Maximum number of SQL statements retained in query history (ring buffer) */
    private const MAX_QUERY_HISTORY = 200;

    /** @var array<string, Database> Registry of named Database instances */
    private static array $instances = [];

    /** @var array<string, string> Registry of driver type aliases to driver class names */
    private static array $driverRegistry = [
        'mysql' => MySQL::class,
        'mariadb' => MySQL::class,
        'pgsql' => PostgreSQL::class,
        'postgres' => PostgreSQL::class,
        'postgresql' => PostgreSQL::class,
        'sqlite' => SQLite::class,
        'sqlite3' => SQLite::class,
    ];

    /** @var PDO|null The underlying PDO adapter for executing queries */
    private ?PDO $adapter = null;

    /** @var Driver|null The active database driver instance */
    private ?Driver $driver = null;

    /** @var bool Whether a database connection has been established */
    private bool $connected = false;

    /** @var string Table name prefix applied to all table references */
    private string $prefix = '';

    /** @var array<string> History of executed SQL statements (ring buffer) */
    private array $queried = [];

    /** @var int Ring buffer write index — total queries recorded since last clear */
    private int $queryIndex = 0;

    /** @var int Number of rows affected by the last query */
    private int $affected_rows = 0;

    /** @var StatementPool|null Prepared statement cache with LRU eviction */
    private ?StatementPool $statementPool = null;

    /** @var Transaction|null Transaction manager for nested transaction support */
    private ?Transaction $transaction = null;

    /**
     * Database constructor.
     *
     * @param string $name
     */
    public function __construct(private string $name = '')
    {
        // Generate a random name if none provided
        $this->name = \trim($this->name);
        if (!$this->name) {
            $this->name = 'Database_' . \sprintf('%04x%04x', \random_int(0, 0xffff), \random_int(0, 0xffff));
        }
    }

    /**
     * Get the Database instance by given name.
     *
     * @deprecated Use the DI Container instead: $container->make(Database::class, ['name' => $name])
     *
     * @param string $name
     *
     * @return Database|null
     */
    public static function getInstance(string $name): ?self
    {
        if (!isset(self::$instances[$name])) {
            self::$instances[$name] = new self($name);
        }

        return self::$instances[$name];
    }

    /**
     * Get the application's shared Database instance — the one the app itself
     * registered AND connected (the convention: `Database::getInstance('main')`
     * connected during the app's bootstrap, as the database_demo does).
     *
     * CONTRACT (deliberately stricter than getInstance()): an instance that was
     * never registered, or was lazily registered but never successfully
     * connected, resolves to NULL. An unconnected instance is operationally
     * indistinguishable from no database, and callers this method exists for
     * (queue CLI, razymod/queue-admin) degrade explicitly on null instead of
     * failing mid-query. This method never creates instances (contrast the
     * deprecated getInstance() lazy-create) — shared means "shared with the
     * app", not "created on demand by a consumer".
     *
     * Fixes the phantom this API was called under since the queue tool shipped
     * (6 callers, zero definitions): queue work silently degraded, and the
     * published razymod/queue-admin commands errored on first call.
     *
     * @param string $name instance name the app conventionally connects
     *
     * @return Database|null connected shared instance, null = not available
     */
    public static function getSharedInstance(string $name = 'main'): ?self
    {
        $instance = self::$instances[$name] ?? null;

        return ($instance !== null && $instance->isConnected()) ? $instance : null;
    }

    /**
     * Reset the static instance registry. Used in worker mode between requests.
     */
    public static function resetInstances(): void
    {
        self::$instances = [];
    }

    /**
     * Register a custom database driver.
     *
     * Allows third-party code to extend Razy's database support with custom driver implementations.
     * The driver class must extend `Razy\Database\Driver`.
     *
     * @param string $type The driver type identifier (e.g., 'oracle', 'sqlsrv')
     * @param string $className Fully-qualified class name of the Driver subclass
     *
     * @throws Error If the class does not extend Driver
     */
    public static function registerDriver(string $type, string $className): void
    {
        if (!\is_subclass_of($className, Driver::class)) {
            throw new ConnectionException("Driver class '{$className}' must extend " . Driver::class);
        }
        self::$driverRegistry[\strtolower($type)] = $className;
    }

    /**
     * Create a driver instance by type.
     *
     * Uses the driver registry to resolve type aliases to concrete driver classes.
     * Custom drivers can be registered via `registerDriver()`.
     *
     * @param string $type Driver type: mysql, pgsql, sqlite, or any registered custom type
     *
     * @return Driver
     *
     * @throws Error If the driver type is not registered
     */
    public static function createDriver(string $type): Driver
    {
        $normalizedType = \strtolower($type);

        if (!isset(self::$driverRegistry[$normalizedType])) {
            throw new ConnectionException("Unsupported database driver: {$type}");
        }

        $className = self::$driverRegistry[$normalizedType];

        return new $className();
    }

    /**
     * RZ-08: create and connect a Database from a connection URL.
     *
     * Accepts `postgresql://`, `postgres://`, `pgsql://`, `mysql://`, `mariadb://`, `sqlite:///abs/path` and
     * `sqlite::memory:` (see parseUrl()). Opens a new server session and registers it for getSharedInstance($name).
     *
     * @param string $url Connection URL, e.g. `Env::string('DATABASE_URL')`
     * @param string $name Instance name for getSharedInstance()
     * @param bool $persistent Share the session, see Driver::resolveConnectionOptions()
     *
     * @throws ConfigurationException If the URL is malformed
     * @throws ConnectionException If the connection fails (the message never contains the password)
     */
    public static function fromUrl(string $url, string $name = 'main', bool $persistent = false): self
    {
        [$driver, $config] = self::parseUrl($url);
        $db = new self($name);
        if (!$db->connectWithDriver($driver, $config + ($persistent ? ['persistent' => true] : []))) {
            $where = $driver === self::DRIVER_SQLITE
                ? (string) $config['database']
                : ($config['host'] ?? '') . (isset($config['port']) ? ':' . $config['port'] : '') . '/' . ($config['database'] ?? '');
            throw new ConnectionException("Cannot connect to {$driver} database at {$where}.");
        }
        self::$instances[$name] = $db;

        return $db;
    }

    /**
     * RZ-08: split a connection URL into a driver type and a connectWithDriver() config.
     *
     * Query options: `sslmode`, `connect_timeout`, `application_name`, `charset` (pgsql);
     * `charset` (mysql). Any other option is rejected rather than ignored, and
     * host, database and option values must be plain tokens (no whitespace,
     * quotes, backslashes or `;`), since they are spliced into the DSN.
     *
     * @return array{0: string, 1: array<string, mixed>}
     *
     * @throws ConfigurationException If the URL is malformed or names an unknown driver/option
     */
    public static function parseUrl(string $url): array
    {
        $url = \trim($url);
        if (\preg_match('#^sqlite3?:(.*)$#i', $url, $m)) {
            $path = \str_starts_with($m[1], '//') ? \substr($m[1], 2) : $m[1];
            if ($path === '') {
                throw new ConfigurationException('Database URL: sqlite needs a file path or :memory:.');
            }
            $path = \rawurldecode($path);
            // No options for sqlite: a '?' would silently become part of the
            // file name, and ';' separates PDO DSN fields.
            if (\strpbrk($path, '?;#') !== false) {
                throw new ConfigurationException("Database URL: sqlite path must not contain '?', ';' or '#'.");
            }

            return [self::DRIVER_SQLITE, ['database' => $path]];
        }

        $parts = \parse_url($url);
        $scheme = \is_array($parts) ? \strtolower($parts['scheme'] ?? '') : '';
        $driver = match ($scheme) {
            'postgresql', 'postgres', 'pgsql' => self::DRIVER_PGSQL,
            'mysql', 'mariadb' => self::DRIVER_MYSQL,
            default => throw new ConfigurationException(
                'Database URL must start with postgresql://, mysql:// or sqlite: (got ' . ($scheme === '' ? 'no scheme' : "'{$scheme}'") . ').',
            ),
        };
        $database = \rawurldecode(\ltrim($parts['path'] ?? '', '/'));
        if (!isset($parts['host']) || $database === '') {
            throw new ConfigurationException('Database URL needs a host and a database name.');
        }

        $config = ['host' => \trim($parts['host'], '[]')];
        if (isset($parts['port'])) {
            $config['port'] = (int) $parts['port'];
        }
        $config['username'] = \rawurldecode($parts['user'] ?? '');
        $config['password'] = \rawurldecode($parts['pass'] ?? '');
        $config['database'] = $database;

        $allowed = $driver === self::DRIVER_PGSQL
            ? ['sslmode', 'connect_timeout', 'application_name', 'charset']
            : ['charset'];
        \parse_str($parts['query'] ?? '', $options);
        foreach ($options as $key => $value) {
            if (!\in_array($key, $allowed, true) || !\is_string($value)) {
                throw new ConfigurationException("Database URL option '{$key}' is not supported for {$driver}.");
            }
            $config[$key] = $value;
        }
        // Every value except the credentials lands in a DSN (libpq conninfo for
        // pgsql: `;` and whitespace separate keywords, quotes and backslashes
        // are syntax) or, for charset, in a SQL string. Allow only plain tokens.
        $rules = [
            'host' => '/^[A-Za-z0-9._:\/-]+$/',
            'database' => '/^[A-Za-z0-9._\/-]+$/',
            'sslmode' => '/^(disable|allow|prefer|require|verify-ca|verify-full)$/',
            'connect_timeout' => '/^\d{1,4}$/',
            'application_name' => '/^[A-Za-z0-9._-]{1,63}$/',
            'charset' => '/^[A-Za-z0-9_-]{1,32}$/',
        ];
        foreach ($rules as $key => $pattern) {
            if (isset($config[$key]) && !\preg_match($pattern, (string) $config[$key])) {
                throw new ConfigurationException("Database URL {$key} has characters that are not allowed.");
            }
        }

        return [$driver, $config];
    }

    /**
     * Clear the executed SQL statement history.
     *
     * @return self Chainable
     */
    public function clearQueried(): self
    {
        $this->queried = [];
        $this->queryIndex = 0;

        return $this;
    }

    /**
     * Clear the prepared statement cache.
     * Should be called at end of worker mode request cycles to free resources.
     *
     * @return self Chainable
     */
    public function clearStatementPool(): self
    {
        $this->statementPool?->clear();

        return $this;
    }

    /**
     * Start connect to database (legacy MySQL method for backward compatibility).
     *
     * @param string $host
     * @param string $username
     * @param string $password
     * @param string $database
     *
     * @return bool
     *
     * @deprecated Use connectWithDriver() for new code
     */
    public function connect(string $host, string $username, string $password, string $database): bool
    {
        return $this->connectWithDriver(self::DRIVER_MYSQL, [
            'host' => $host,
            'username' => $username,
            'password' => $password,
            'database' => $database,
        ]);
    }

    /**
     * Connect to database using a driver.
     *
     * @param string $driverType Driver type: mysql, pgsql, sqlite
     * @param array $config Connection configuration; `persistent` => true shares the server session (Driver::resolveConnectionOptions())
     *
     * @return bool
     */
    public function connectWithDriver(string $driverType, array $config): bool
    {
        try {
            $this->driver = self::createDriver($driverType);

            if ($this->driver->connect($config)) {
                $this->adapter = $this->driver->getAdapter();
                $this->statementPool = new StatementPool($this->adapter);
                $this->transaction = new Transaction($this->adapter);
                $this->connected = true;
                return true;
            }

            return false;
        } catch (Exception) {
            return false;
        }
    }

    /**
     * Get the current database driver.
     *
     * @return Driver|null
     */
    public function getDriver(): ?Driver
    {
        return $this->driver;
    }

    /**
     * Get the prepared-statement pool (keyed on SQL templates), or null when not connected.
     *
     * @return StatementPool|null
     */
    public function getStatementPool(): ?StatementPool
    {
        return $this->statementPool;
    }

    /**
     * Get the database driver type.
     *
     * @return string|null 'mysql', 'pgsql', 'sqlite' or null when not connected
     */
    public function getDriverType(): ?string
    {
        return $this->driver?->getType();
    }

    /**
     * Set the database timezone.
     *
     * @param string $timezone
     *
     * @return $this
     *
     * @throws Error If no driver is connected
     */
    public function setTimezone(string $timezone): static
    {
        if (!$this->driver) {
            throw new ConnectionException('Cannot set timezone: no database driver connected.');
        }

        $this->driver->setTimezone($timezone);

        return $this;
    }

    /**
     * Execute the Statement entity.
     *
     * @param Statement $statement
     *
     * @return Query
     *
     * @throws Throwable
     */
    public function execute(Statement $statement): Query
    {
        // RZ-02: values are bound, never interpolated. The SQL template only
        // depends on the query shape, so the statement pool reuses it.
        $compiled = $statement->compile();
        $sql = $compiled['sql'];
        $params = $compiled['params'];
        $driverType = $this->getDriverType();
        $insideTransaction = $this->isInsideTransaction();

        try {
            // Use statement pool for cached prepare (LRU eviction), fallback to direct prepare
            $pdoStatement = $this->statementPool
                ? $this->statementPool->getOrPrepare($sql)
                : $this->adapter->prepare($sql);
            if ($pdoStatement) {
                ParameterBinder::bindAll($pdoStatement, $params, $driverType);
                $pdoStatement->execute();
                $this->affected_rows = $pdoStatement->rowCount();
            }
        } catch (Exception $e) {
            // RZ-DB-RETRY: the transaction died with its link. Run again on a new
            // one, this statement would commit on its own.
            if (!$insideTransaction && $e instanceof PDOException && $this->driver?->isConnectionLoss($e) && $this->recoverConnection()) {
                // One honest retry on the resurrected link (pool purged inside).
                try {
                    $pdoStatement = $this->statementPool
                        ? $this->statementPool->getOrPrepare($sql)
                        : $this->adapter->prepare($sql);
                    if ($pdoStatement) {
                        ParameterBinder::bindAll($pdoStatement, $params, $driverType);
                        $pdoStatement->execute();
                        $this->affected_rows = $pdoStatement->rowCount();
                    }
                } catch (Exception $again) {
                    throw new QueryException($again->getMessage(), 500, $again, $sql);
                }
            } else {
                throw new QueryException($e->getMessage(), 500, $e, $sql);
            }
        }

        // Record the executed SQL in the query history (ring buffer) as a
        // debug literal, so getQueried()/getLastQueried() read as before.
        $this->recordQuery($statement->interpolate($compiled));

        $query = new Query($statement, $pdoStatement);
        // The pooled statement stays busy while this result can still be read.
        $this->statementPool?->claim($sql, $pdoStatement, $query);

        return $query;
    }

    /**
     * Create a view table by given select statement and table name.
     *
     * @param Statement $statement
     * @param string $viewTableName
     *
     * @return bool
     *
     * @throws Error
     * @throws Throwable
     */
    public function createViewTable(Statement $statement, string $viewTableName): bool
    {
        $viewTableName = \trim($viewTableName);
        if (!$viewTableName) {
            throw new QueryException('View table name cannot be empty.');
        }

        // Validate view table name is a safe SQL identifier (letters, digits, underscores)
        if (!\preg_match('/^[a-zA-Z_]\w*$/', $viewTableName)) {
            throw new QueryException('Invalid view table name: only letters, digits and underscores are allowed.');
        }

        if ($statement->getType() !== 'select') {
            throw new QueryException('The type of the statement must be a select syntax');
        }

        // Prepend the table prefix and build the CREATE VIEW SQL
        $viewTableName = $this->prefix . $viewTableName;
        $sql = 'CREATE VIEW ' . $viewTableName . ' AS ' . $statement->getSyntax();

        $this->recordQuery($sql);
        try {
            $pdoStatement = $this->adapter->prepare($sql);
            if ($pdoStatement) {
                $pdoStatement->execute();
            }
            return true;
        } catch (Exception $e) {
            throw new QueryException($e->getMessage(), 500, $e, $sql);
        }
    }

    /**
     * Check if the table is existing.
     *
     * @param string $tableName
     *
     * @return bool
     */
    public function isTableExists(string $tableName): bool
    {
        $tableName = \trim($tableName);
        if (!$tableName) {
            return false;
        }

        // Validate table name is a safe SQL identifier
        if (!\preg_match('/^[a-zA-Z_]\w*$/', $tableName)) {
            return false;
        }

        // Apply the configured table prefix
        $tableName = $this->prefix . $tableName;

        if (!$this->driver) {
            return false;
        }

        return $this->driver->tableExists($tableName);
    }

    /**
     * Get the affected row by latest query.
     *
     * @return int
     */
    public function affectedRows(): int
    {
        return $this->affected_rows;
    }

    /**
     * Get the collation list.
     *
     * @param string $charset The support charset name
     *
     * @return array The collation list
     *
     * @throws Error If no driver is connected
     */
    public function getCollation(string $charset): array
    {
        if (!$this->driver) {
            throw new ConnectionException('Cannot get collation: no database driver connected.');
        }

        return $this->driver->getCollation($charset);
    }

    /**
     * Get the support charset list.
     *
     * @return array The support charset list
     *
     * @throws Error If no driver is connected
     */
    public function getCharset(): array
    {
        if (!$this->driver) {
            throw new ConnectionException('Cannot get charset: no database driver connected.');
        }

        return $this->driver->getCharset();
    }

    /**
     * Get the database adapter resource.
     *
     * @return PDO The database adapter resource
     */
    public function getDBAdapter(): ?PDO
    {
        return $this->adapter;
    }

    /**
     * Get the latest executed SQL statement.
     *
     * @return string The SQL statement, or empty string if no queries recorded
     */
    public function getLastQueried(): string
    {
        if ($this->queryIndex === 0) {
            return '';
        }
        return $this->queried[($this->queryIndex - 1) % self::MAX_QUERY_HISTORY];
    }

    /**
     * Get the name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get the table prefix.
     *
     * @return string
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Set the table prefix.
     *
     * @param string $prefix
     *
     * @return $this
     */
    public function setPrefix(string $prefix): self
    {
        $this->prefix = $prefix;
        return $this;
    }

    /**
     * Get a list of the executed SQL statements (most recent MAX_QUERY_HISTORY).
     *
     * When fewer than MAX_QUERY_HISTORY queries have been recorded, returns them
     * in insertion order. When the ring buffer has wrapped, returns entries
     * from oldest to newest.
     *
     * @return array An array of executed SQL statements in chronological order
     */
    public function getQueried(): array
    {
        if ($this->queryIndex <= self::MAX_QUERY_HISTORY) {
            return $this->queried;
        }
        // Ring buffer has wrapped — reorder oldest→newest
        $start = $this->queryIndex % self::MAX_QUERY_HISTORY;
        return \array_merge(
            \array_slice($this->queried, $start),
            \array_slice($this->queried, 0, $start),
        );
    }

    /**
     * Get the total number of queries executed since last clear.
     *
     * Unlike count(getQueried()) which is capped at MAX_QUERY_HISTORY,
     * this returns the true total.
     *
     * @return int
     */
    public function getTotalQueryCount(): int
    {
        return $this->queryIndex;
    }

    /**
     * Create an insert statement.
     *
     * @param string $tableName The table name
     * @param array $dataset An array contains the column name and its value
     * @param array $duplicateKeys A set of columns to check the duplicate key
     *
     * @return Statement The Statement object
     *
     * @throws Error
     */
    public function insert(string $tableName, array $dataset, array $duplicateKeys = []): Statement
    {
        return $this->prepare()->insert($tableName, $dataset, $duplicateKeys);
    }

    /**
     * Get the Statement.
     *
     * @param string $sql
     *
     * @return Statement
     */
    public function prepare(string $sql = ''): Statement
    {
        if ('' !== $sql) {
            return new Statement($this, $sql);
        }

        return new Statement($this);
    }

    /**
     * Get the connection status.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * Return the last insert id.
     *
     * @return int The last insert id
     */
    public function lastID(): int
    {
        return (int) $this->adapter->lastInsertId();
    }

    /**
     * Create a update statement.
     *
     * @param string $tableName The table name
     * @param array $updateSyntax An array contains the column name or update syntax
     *
     * @return Statement The Statement object
     *
     * @throws Throwable
     */
    public function update(string $tableName, array $updateSyntax): Statement
    {
        return $this->prepare()->update($tableName, $updateSyntax);
    }

    /**
     * @param string $tableName
     * @param array $parameters
     * @param string $whereSyntax
     *
     * @return Statement
     *
     * @throws Error
     */
    public function delete(string $tableName, array $parameters = [], string $whereSyntax = ''): Statement
    {
        return $this->prepare()->delete($tableName, $parameters, $whereSyntax);
    }

    // alias.x:max[binding,value]

    /**
     * Build a SELECT statement that retrieves the row with the maximum value
     * for a given column, grouped by a binding column. Uses a self-join with
     * a subquery alias to find the maximum value per group.
     *
     * @deprecated v1.0.3-beta — DO NOT USE: this method has never been
     *     executable. It overwrites its own validated table name with a GUID
     *     (:664-665) and emits an unresolvable FROM clause; the `latest`
     *     alias it advertises can therefore never bind. It also has zero
     *     callers repo-wide. Scheduled for removal in the next major (RZ-012).
     *     For greatest-N-per-group today: the Statement `Max` plugin
     *     (src/plugins/Statement/Max.php) or an explicit
     *     `$db->prepare()->select()->…->join(...)` chain (RZ-003).
     *
     * @param string $tableName The table name
     * @param string $binding The column to group by
     * @param string $valueColumn The column to find the MAX of
     * @param array $extraSelect Additional columns to include in the SELECT
     *
     * @return Statement
     *
     * @throws Error
     */
    public function getMaxStatement(string $tableName, string $binding, string $valueColumn, array $extraSelect = []): Statement
    {
        $tableName = \trim($tableName);
        if (!\preg_match('/^[a-z]\w*$/', $tableName)) {
            throw new QueryException('The table name format is invalid');
        }
        $binding = Statement::standardizeColumn($binding);
        $valueColumn = Statement::standardizeColumn($valueColumn);
        if (!$binding) {
            throw new QueryException('Incorrect format of the binding column.');
        }

        if (!$valueColumn) {
            throw new QueryException('Incorrect format of the value column.');
        }

        $selectColumn = '';
        if (\count($extraSelect)) {
            foreach ($extraSelect as $column) {
                $column = Statement::standardizeColumn($column);
                if ($column) {
                    $selectColumn .= ($selectColumn) ? ', ' . $column : $column;
                }
            }
        }

        if (!$selectColumn) {
            $selectColumn = '*';
        }

        // Build the self-join: main table joined with a subquery that provides MAX values per binding group
        $alias = StringUtil::guid();
        $tableName = StringUtil::guid();
        // lint-allow: RZ-019 deprecated max() splices the caller's identifiers (see its @deprecated note); never pass input
        $statement = $this->prepare()->select($selectColumn)->from('a.' . $tableName . '-' . $alias . '.' . $tableName . '[' . $binding . ']');
        // lint-allow: RZ-019 same deprecated max(): caller identifiers, never input
        $statement->alias('latest')->select('MAX(' . $valueColumn . ') as ' . $valueColumn . ', ' . $binding)->from($tableName);

        return $statement;
    }

    /**
     * Begin a database transaction.
     *
     * Supports nesting: the first call uses PDO::beginTransaction(),
     * subsequent calls create savepoints automatically.
     *
     * @throws TransactionException If no connection or PDO begin fails
     */
    public function beginTransaction(): void
    {
        $this->ensureTransaction(true);
        $this->transaction->begin();
    }

    /**
     * Commit the current transaction level.
     *
     * If nested, releases the current savepoint. If outermost, commits the PDO transaction.
     *
     * @throws TransactionException If no active transaction
     */
    public function commit(): void
    {
        $this->ensureTransaction();
        $this->transaction->commit();
    }

    /**
     * Rollback the current transaction level.
     *
     * If nested, rolls back to the current savepoint. If outermost, rolls back the PDO transaction.
     *
     * @throws TransactionException If no active transaction
     */
    public function rollback(): void
    {
        $this->ensureTransaction();
        $this->transaction->rollback();
    }

    /**
     * Check if a transaction is currently active.
     *
     * @return bool True if a transaction is in progress
     */
    public function inTransaction(): bool
    {
        return $this->transaction?->active() ?? false;
    }

    /**
     * Execute a callback within a transaction.
     *
     * Automatically commits on success, rolls back on exception.
     * Supports nesting — inner calls create savepoints.
     *
     * @template T
     *
     * @param callable(Database): T $callback Receives this Database instance
     *
     * @return T The callback's return value
     *
     * @throws Throwable Re-throws after rollback
     */
    public function transaction(callable $callback): mixed
    {
        $this->ensureTransaction(true);

        $this->transaction->begin();

        try {
            $result = $callback($this);
            $this->transaction->commit();

            return $result;
        } catch (Throwable $e) {
            $this->transaction->rollback();

            throw $e;
        }
    }

    /**
     * Get the current transaction nesting level.
     *
     * @return int 0 when no transaction is active
     */
    public function getTransactionLevel(): int
    {
        return $this->transaction?->level() ?? 0;
    }

    /**
     * Get the Transaction manager instance.
     *
     * @return Transaction|null
     */
    public function getTransaction(): ?Transaction
    {
        return $this->transaction;
    }

    /**
     * Whether a statement would run inside a transaction: this object's own, or one
     * opened on the PDO directly. PDO still reports a transaction that died with its
     * link, so one this object has already ended does not count (RZ-DB-RETRY).
     */
    private function isInsideTransaction(): bool
    {
        return $this->inTransaction()
            || ($this->adapter?->inTransaction() && !$this->transaction?->diedWithItsLink($this->driver));
    }

    /**
     * Ask the driver to rebuild the link and resynchronize the state this
     * object caches from it: the adapter reference and the prepared-statement
     * pool (every cached PDOStatement belongs to the dead link).
     */
    private function recoverConnection(): bool
    {
        if ($this->driver === null || $this->driver->isReconnectSuppressed() || !$this->driver->reconnect()) {
            return false;
        }

        $this->adapter = $this->driver->getAdapter();
        if ($this->adapter === null) {
            return false;
        }

        // The pool and the transaction wrapper both hold the OLD link object —
        // both are rebuilt against the resurrected adapter, or the retry dies
        // on the dead handle exactly like before (caught by fault-injection
        // probe 2026-09).
        $this->statementPool = new StatementPool($this->adapter);
        $this->transaction = new Transaction($this->adapter);

        return true;
    }

    /**
     * Ensure the transaction manager is available.
     *
     * @throws TransactionException If no database connection established
     */
    private function ensureTransaction(bool $toBegin = false): void
    {
        if (!$this->transaction) {
            throw new TransactionException('Cannot manage transactions: no database connection established.');
        }
        if ($toBegin && $this->transaction->diedWithItsLink($this->driver) && !$this->recoverConnection()) {
            throw new TransactionException('Cannot begin: the database link is lost and a new one could not be opened.');
        }
    }

    /**
     * Record an executed SQL statement in the ring buffer.
     *
     * Overwrites the oldest entry when MAX_QUERY_HISTORY is exceeded,
     * preventing unbounded memory growth in long-running Worker Mode processes.
     *
     * @param string $sql The SQL statement to record
     */
    private function recordQuery(string $sql): void
    {
        $this->queried[$this->queryIndex % self::MAX_QUERY_HISTORY] = $sql;
        $this->queryIndex++;
    }
}
