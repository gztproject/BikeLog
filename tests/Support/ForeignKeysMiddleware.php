<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * SQLite does not hold rows to their foreign keys unless it is asked to, on
 * every connection. The servers the app runs on always do, so a test that
 * deletes something switches this on first: deleting rows in the wrong order
 * then fails in the test the way it would on a real install.
 *
 * Off unless a test says so; then the test database is SQLite.
 */
final class ForeignKeysMiddleware implements Middleware
{
    public static bool $enforce = false;

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Connection
            {
                $connection = parent::connect($params);
                if (ForeignKeysMiddleware::$enforce) {
                    $connection->exec('PRAGMA foreign_keys = ON');
                }

                return $connection;
            }
        };
    }
}
