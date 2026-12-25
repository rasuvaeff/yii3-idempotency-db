<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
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
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

use function Rasuvaeff\Understudy\when;

/**
 * When several requests find the same expired claim, each deletes it and
 * inserts its own, and the database may pick one of them as a deadlock victim
 * (#49). Outside a transaction that is "a rival is taking the key", not a
 * server error. Inside the caller's transaction the database has rolled the
 * transaction back, so the failure is passed on.
 *
 * SQLite does not deadlock this way, so the failing statement is scripted: the
 * connection is the real one, except that the write commands fail the way
 * MySQL and PostgreSQL report a deadlock. The real race runs in
 * `CrossDatabaseMigrationTest`.
 */
#[Test]
#[Covers(DbIdempotencyStorage::class)]
final class DeadlockTest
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
     * @param array<int, int|string> $errorInfo
     */
    #[DataProvider('deadlockProvider')]
    public function aClaimThatLosesADeadlockIsToldTheKeyIsTaken(array $errorInfo): void
    {
        $storage = $this->storage($this->failingWrites($errorInfo));

        Assert::null($storage->claim(key: new IdempotencyKey('k'), fingerprint: new IdempotencyFingerprint('h')));
    }

    /**
     * @param array<int, int|string> $errorInfo
     */
    #[DataProvider('deadlockProvider')]
    public function aStoreThatLosesADeadlockOnItsInsertWritesNothing(array $errorInfo): void
    {
        $key = new IdempotencyKey('k');
        $fingerprint = new IdempotencyFingerprint('h');
        $claim = $this->storage($this->real)->claim(key: $key, fingerprint: $fingerprint);
        Assert::notNull($claim);
        // the claim row is gone (a takeover removed it), so store() falls back to its insert
        $this->real->createCommand()->delete('idempotency_keys')->execute();
        $db = $this->failingWrites($errorInfo);

        $stored = $this->storage($db)->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'ok'),
            expiresAt: new \DateTimeImmutable('2026-06-11 13:00:00'),
        ));

        Assert::false($stored);
    }

    /**
     * @param array<int, int|string> $errorInfo
     */
    #[DataProvider('deadlockProvider')]
    public function aLoadWhoseCleanupLosesADeadlockStillAnswers(array $errorInfo): void
    {
        $key = new IdempotencyKey('k');
        $early = $this->storage($this->real, '2026-06-11 10:00:00');
        Assert::notNull($early->claim(key: $key, fingerprint: new IdempotencyFingerprint('h')));

        // the claim has expired: load() tries to delete it and a rival is doing the same
        Assert::null($this->storage($this->failingWrites($errorInfo))->load(key: $key));
    }

    public static function deadlockProvider(): iterable
    {
        yield 'MySQL and MariaDB: error 1213' => [['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction']];
        yield 'PostgreSQL: SQLSTATE 40P01' => [['40P01', 7, 'ERROR:  deadlock detected']];
    }

    /**
     * @param array<int, int|string>|null $errorInfo
     */
    #[DataProvider('otherFailureProvider')]
    public function anyOtherFailureIsPassedOn(?array $errorInfo): void
    {
        $failing = $this->storage($this->failingWrites($errorInfo));
        $key = new IdempotencyKey('k');
        Assert::notNull($this->storage($this->real, '2026-06-11 10:00:00')->claim(key: $key, fingerprint: new IdempotencyFingerprint('h')));
        $thrown = [];

        foreach ([
            static fn(): mixed => $failing->claim(key: new IdempotencyKey('other'), fingerprint: new IdempotencyFingerprint('h')),
            static fn(): mixed => $failing->load(key: $key),
        ] as $call) {
            try {
                $call();
            } catch (Exception $e) {
                $thrown[] = $e->getMessage();
            }
        }

        Assert::same($thrown, ['scripted failure', 'scripted failure']);
    }

    public static function otherFailureProvider(): iterable
    {
        yield 'lock wait timeout' => [['HY000', 1205, 'Lock wait timeout exceeded']];
        yield 'server gone' => [['HY000', 2006, 'MySQL server has gone away']];
        yield 'a serialization failure that is not a deadlock' => [['40001', 1020, 'Record has changed since last read']];
        yield 'PostgreSQL: another class 40 state' => [['40001', 7, 'could not serialize access']];
        yield 'the driver error number under another state position' => [[1213, '40P01x', '']];
        yield 'no details at all' => [[]];
        yield 'details unknown' => [null];
    }

    /**
     * @param array<int, int|string> $errorInfo
     */
    #[DataProvider('deadlockProvider')]
    public function insideATransactionADeadlockIsPassedOn(array $errorInfo): void
    {
        $key = new IdempotencyKey('k');
        Assert::notNull($this->storage($this->real, '2026-06-11 10:00:00')->claim(key: $key, fingerprint: new IdempotencyFingerprint('h')));
        $db = $this->failingWrites($errorInfo);
        $storage = $this->storage($db);
        $thrown = [];

        $transaction = $db->beginTransaction();

        foreach ([
            static fn(): mixed => $storage->claim(key: new IdempotencyKey('other'), fingerprint: new IdempotencyFingerprint('h')),
            static fn(): mixed => $storage->load(key: $key),
        ] as $call) {
            try {
                $call();
            } catch (Exception $e) {
                $thrown[] = $e->getMessage();
            }
        }

        $transaction->rollBack();

        Assert::same($thrown, ['scripted failure', 'scripted failure']);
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
        when(static fn() => $command->execute())->throws(new Exception('scripted failure', $errorInfo));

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
