<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Support;

use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The live server `IDEMPOTENCY_TEST_DB` names — `mysql`, `mariadb` or `pgsql`,
 * as the `database-integration` job of CI starts them (database and password
 * `idempotency`). The test and the contender processes it spawns connect the
 * same way.
 */
final readonly class TestConnection
{
    public const array SERVERS = ['mysql', 'mariadb', 'pgsql'];

    /**
     * The configured server, or null when the suite runs without one.
     */
    public static function configured(): ?string
    {
        $database = getenv('IDEMPOTENCY_TEST_DB');

        return \in_array($database, self::SERVERS, strict: true) ? $database : null;
    }

    public static function open(string $database): ConnectionInterface
    {
        $cache = new SchemaCache(psrCache: new MemorySimpleCache());

        if ($database === 'pgsql') {
            return new PgsqlConnection(
                driver: new PgsqlDriver(
                    dsn: sprintf('pgsql:host=127.0.0.1;port=%s;dbname=idempotency', getenv('IDEMPOTENCY_TEST_PGSQL_PORT') ?: '5432'),
                    username: 'postgres',
                    password: 'idempotency',
                ),
                schemaCache: $cache,
            );
        }

        $port = $database === 'mariadb'
            ? (getenv('IDEMPOTENCY_TEST_MARIADB_PORT') ?: '3307')
            : (getenv('IDEMPOTENCY_TEST_MYSQL_PORT') ?: '3306');

        return new MysqlConnection(
            driver: new MysqlDriver(
                dsn: sprintf('mysql:host=127.0.0.1;port=%s;dbname=idempotency;charset=utf8mb4', $port),
                username: 'root',
                password: 'idempotency',
            ),
            schemaCache: $cache,
        );
    }
}
