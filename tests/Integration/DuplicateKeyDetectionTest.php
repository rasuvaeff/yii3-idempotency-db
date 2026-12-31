<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260822000000AddBodyEncodingColumn;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

use function Rasuvaeff\Understudy\when;

/**
 * A write that fails means "the key is taken" only when the database reports a
 * duplicate key. yiisoft/db raises `IntegrityException` for a locked database, a
 * lock wait timeout and a lost connection as well (#56).
 */
#[Test]
#[Covers(DbIdempotencyStorage::class)]
final class DuplicateKeyDetectionTest
{
    private const string NOW = '2026-06-11 12:00:00';

    private SqliteConnection $real;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->real = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $builder = new MigrationBuilder($this->real, new NullMigrationInformer());
        (new M260611000000CreateIdempotencyKeysTable())->up($builder);
        (new M260822000000AddBodyEncodingColumn())->up($builder);
    }

    /**
     * @param array<int, int|string>|null $errorInfo
     */
    #[DataProvider('failureProvider')]
    public function onlyADuplicateKeyIsATakenKey(string $driver, ?array $errorInfo, bool $taken): void
    {
        $db = $this->failingWrites($errorInfo);
        when(static fn() => $db->getDriverName())->returns($driver);
        $storage = $this->storage($db);
        $thrown = null;

        try {
            Assert::null($storage->claim(key: new IdempotencyKey('k'), fingerprint: new IdempotencyFingerprint('h')));
        } catch (IntegrityException $failure) {
            $thrown = $failure;
        }

        Assert::same(!$thrown instanceof \Yiisoft\Db\Exception\IntegrityException, $taken);
    }

    public static function failureProvider(): iterable
    {
        yield 'mysql: duplicate entry' => ['mysql', ['23000', 1062, "Duplicate entry 'k' for key 'PRIMARY'"], true];
        yield 'mysql: lock wait timeout' => ['mysql', ['HY000', 1205, 'Lock wait timeout exceeded'], false];
        yield 'mysql: no details' => ['mysql', null, false];
        yield 'pgsql: unique violation' => ['pgsql', ['23505', 7, 'ERROR:  duplicate key value'], true];
        yield 'pgsql: no connection' => ['pgsql', ['HY000', 7, 'no connection to the server'], false];
        yield 'pgsql: no details' => ['pgsql', null, false];
        yield 'sqlite: the primary key' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: idempotency_keys.key'], true];
        yield 'sqlite: locked' => ['sqlite', ['HY000', 5, 'database is locked'], false];
        yield 'sqlite: no details' => ['sqlite', null, false];
    }

    private function storage(ConnectionInterface $db, string $now = self::NOW): DbIdempotencyStorage
    {
        return new DbIdempotencyStorage(
            db: $db,
            clock: new readonly class (new \DateTimeImmutable($now)) implements ClockInterface {
                public function __construct(
                    private \DateTimeImmutable $now,
                ) {}

                #[\Override]
                public function now(): \DateTimeImmutable
                {
                    return $this->now;
                }
            },
            gcDivisor: 0,
        );
    }

    /**
     * The real connection, except that a command built for an INSERT or a
     * DELETE fails on `execute()` with the given driver details. Reads go
     * through untouched.
     *
     * @param array<int, int|string>|null $errorInfo
     */
    private function failingWrites(?array $errorInfo): ConnectionInterface
    {
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->insert(Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $command->delete(Arg::any(), Arg::any()))->returns($command);
        // the fenced UPDATE of store() is not part of the race: it finds no
        // claim row, which is what sends store() to its insert
        $updating = Understudy::for(CommandInterface::class);
        when(static fn() => $updating->execute())->returns(0);
        when(static fn() => $command->update(Arg::any(), Arg::any(), Arg::any()))->returns($updating);
        when(static fn() => $command->execute())->throws(new IntegrityException('UNIQUE constraint failed: the message quotes the SQL', $errorInfo));

        $db = Understudy::delegate(ConnectionInterface::class, $this->real);
        // a command created empty is one of the storage's writes; the reads of
        // `Query` arrive with their SQL and stay real
        when(static fn() => $db->createCommand(Arg::any(), Arg::any()))->answers(
            fn(Invocation $call): CommandInterface => ($call->args[0] ?? $call->args['sql'] ?? null) === null
                ? $command
                : $this->real->createCommand(...$call->args),
        );

        return $db;
    }
}
