<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\Idempotency\IdempotencyStorage;
use Rasuvaeff\Idempotency\SharedKeyspaceScopeResolver;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\InjectedFault;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260822000000AddBodyEncodingColumn;
use Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim\ChargingHandler;
use Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim\FaultyStatement;
use Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim\FaultyStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * One client pays under one key and resends until it gets a 2xx, while every
 * storage call fails in turn, and every pair of them. The first attempt meets
 * a payment provider that is down, so the claim is also released; that error,
 * not the one of the storage, must reach the client.
 */
#[Test]
#[Covers(DbIdempotencyStorage::class)]
final class IdempotentChargeFaultSweepTest
{
    private const int CLAIM_TTL_SECONDS = 60;

    private const int ATTEMPTS = 6;

    public function aFailingStorageNeverChargesTheClientTwice(): void
    {
        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults): void {
            self::pay($faults, static fn(DbIdempotencyStorage $storage): IdempotencyStorage => new FaultyStorage(inner: $storage, faults: $faults));
        });

        Assert::same($report->operations, ['load', 'claim', 'release', 'store', 'claimedFingerprint', 'claimedDeadline']);
    }

    /**
     * The same story one level down: single statements fail inside the
     * storage, the garbage collection of every claim included.
     */
    public function aFailingDatabaseNeverChargesTheClientTwice(): void
    {
        $error = static function (array $info): \PDOException {
            $exception = new \PDOException(implode(' ', $info));
            $exception->errorInfo = $info;

            return $exception;
        };
        $sweep = new FaultSweep(
            failures: [
                'connection lost' => static fn(): \PDOException => $error(['HY000', 2013, 'Lost connection to server during query']),
                // A deadlock victim's statement did nothing, so a deadlock cannot be a lost reply.
                'deadlock' => static fn(string $operation, FaultMode $mode): \PDOException => $mode === FaultMode::Fail
                    ? $error(['40001', 1213, 'Deadlock found when trying to get lock'])
                    : $error(['HY000', 2013, 'Lost connection to server during query']),
            ],
            depth: 2,
        );

        $report = $sweep->run(static function (Faults $faults): void {
            self::pay($faults, static function (DbIdempotencyStorage $storage, ConnectionInterface $db) use ($faults): IdempotencyStorage {
                \assert($db instanceof SqliteConnection);
                $db->getActivePdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [FaultyStatement::class, [$faults]]);

                return $storage;
            });
        });

        Assert::same($report->operations, ['SELECT', 'INSERT', 'DELETE', 'UPDATE']);
    }

    /**
     * @param \Closure(DbIdempotencyStorage, ConnectionInterface): IdempotencyStorage $wrap puts the fault points in, on a migrated database
     */
    private static function pay(Faults $faults, \Closure $wrap): void
    {
        $clock = new SimClock();
        $charged = new EffectLedger();
        $handler = new ChargingHandler(charged: $charged);
        $db = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
        (new M260611000000CreateIdempotencyKeysTable())->up($builder);
        (new M260822000000AddBodyEncodingColumn())->up($builder);
        $db->getTableSchema('{{%idempotency_keys}}', refresh: true);
        $storage = $wrap(new DbIdempotencyStorage(db: $db, clock: $clock, claimTtlSeconds: self::CLAIM_TTL_SECONDS, gcDivisor: 1), $db);
        $middleware = new IdempotencyMiddleware(
            keyExtractor: new HeaderIdempotencyKeyExtractor(),
            storage: $storage,
            responseFactory: new Psr17Factory(),
            clock: $clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 86_400,
        );
        $send = static function (bool $fails) use ($middleware, $handler, $charged, $faults): ?string {
            $request = new ServerRequest('POST', '/charge', ['Idempotency-Key' => 'k1'] + ($fails ? ['X-Sim-Fail' => '1'] : []), 'amount=100');
            $before = $charged->count('k1');

            try {
                $response = $middleware->process($request, $handler);
            } catch (InjectedFault|Exception) {
                Assert::same($charged->count('k1'), $before, 'a charged client gets its answer, whatever the storage does');

                if ($fails) {
                    // The sweep after a claim and the release after a failure are cleanups.
                    Assert::false(\in_array($faults->fired()[\count($faults->fired()) - 1], ['release', 'DELETE'], strict: true), 'a failed cleanup never reaches the client');
                }

                return null;
            }

            if ($response->getStatusCode() === 201) {
                return (string) $response->getBody();
            }

            Assert::same($response->getStatusCode(), 409);
            Assert::same($charged->count('k1'), $before, 'a refused request charges nobody');

            return null;
        };

        try {
            $send(true);
        } catch (\RuntimeException $exception) {
            Assert::same($exception->getMessage(), 'Payment provider unavailable');
        }

        Assert::same(array_intersect($faults->fired(), ['store', 'UPDATE']), []);
        // A duplicate that arrives at once, before a stuck claim expires.
        $answer = $send(false);

        for ($attempt = 0; $answer === null && $attempt < self::ATTEMPTS; ++$attempt) {
            $clock->advance(self::CLAIM_TTL_SECONDS + 1);
            $answer = $send(false);
        }

        Assert::same($answer, 'charge #1 for k1');

        // The answer was lost on the way: the client asks once more, at once.
        $again = $send(false);
        Assert::true($again === null || $again === $answer, 'one key never gets two different answers');
        Assert::true($again !== null || $faults->fired() !== [], 'a duplicate is refused only after a failure');
        Assert::same($charged->count('k1'), 1);
    }
}
