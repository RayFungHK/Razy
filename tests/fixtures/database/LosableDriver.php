<?php

declare(strict_types=1);

namespace Razy\Tests\Fixtures;

use PDO;
use PDOException;
use PDOStatement;
use Razy\Database\Driver\MySQL;
use Razy\Database\Driver\SQLite;

/**
 * RZ-DB-RETRY: the MySQL driver's loss and retry rules on an SQLite file, so they run without a server.
 * lose() makes the current link fail like a MySQL link the server has closed; a reconnect opens a new one.
 */
final class LosableDriver extends SQLite
{
    public int $reconnects = 0;

    /** The server stays away: every reconnect fails. */
    public bool $unreachable = false;

    private string $path = '';

    public function connect(array $config): bool
    {
        $this->path = $config['path'];
        $this->adapter = new class('sqlite:' . $this->path, null, null, $this->getConnectionOptions()) extends PDO {
            public bool $lost = false;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return $this->lost ? throw self::gone() : parent::prepare($query, $options);
            }

            public function commit(): bool
            {
                return $this->lost ? throw self::gone() : parent::commit();
            }

            public function rollBack(): bool
            {
                return $this->lost ? throw self::gone() : parent::rollBack();
            }

            private static function gone(): PDOException
            {
                $e = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
                $e->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

                return $e;
            }
        };

        return $this->connected = true;
    }

    public function reconnect(): bool
    {
        $this->reconnects++;

        return !$this->unreachable && $this->connect(['path' => $this->path]);
    }

    public function isConnectionLoss(PDOException $e): bool
    {
        return (new MySQL())->isConnectionLoss($e);
    }

    public function lose(): void
    {
        $this->adapter->lost = true;
    }
}
