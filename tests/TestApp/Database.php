<?php

namespace Perfbase\CakePHP\Tests\TestApp;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Driver\Postgres;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;

/**
 * SQLite always. For MySQL and PostgreSQL set PERFBASE_TEST_MYSQL_HOST /
 * PERFBASE_TEST_PGSQL_HOST (database `perfbase`, user `perfbase`, password
 * `perfbase`; the port from PERFBASE_TEST_MYSQL_PORT / _PGSQL_PORT).
 */
class Database
{
    /**
     * @return array<string, mixed>|null
     */
    public static function config(string $backend, string $directory): ?array
    {
        if ($backend === 'sqlite') {
            return ['className' => Connection::class, 'driver' => Sqlite::class, 'database' => $directory . '/buffer.sqlite'];
        }

        $host = getenv('PERFBASE_TEST_' . strtoupper($backend) . '_HOST');
        if (!$host) {
            return null;
        }

        return [
            'className' => Connection::class,
            'driver' => $backend === 'mysql' ? Mysql::class : Postgres::class,
            'host' => $host,
            'port' => (int)(getenv('PERFBASE_TEST_' . strtoupper($backend) . '_PORT') ?: ($backend === 'mysql' ? 3306 : 5432)),
            'database' => 'perfbase',
            'username' => 'perfbase',
            // A persistent handle is shared between tests, and a collected one rolls back.
            'persistent' => false,
            'password' => 'perfbase',
            'encoding' => $backend === 'mysql' ? 'utf8mb4' : 'utf8',
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function use(array $config): void
    {
        ConnectionManager::drop('default');
        ConnectionManager::setConfig('default', $config);
    }

    public static function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = ConnectionManager::get('default');

        return $connection;
    }

    /**
     * Every table gone, so that the migration runs again.
     */
    public static function reset(): void
    {
        $connection = self::connection();
        foreach ($connection->getSchemaCollection()->listTables() as $table) {
            if (strpos($table, 'sqlite_') !== 0) {
                $connection->execute('DROP TABLE ' . $connection->getDriver()->quoteIdentifier($table));
            }
        }
    }
}
