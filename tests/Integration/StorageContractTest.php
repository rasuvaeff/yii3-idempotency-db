<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\IdempotencyTesting\StorageContract;
use Rasuvaeff\IdempotencyTesting\StorageScenario;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260822000000AddBodyEncodingColumn;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261223000000WidenIdempotencyBody;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261225000000CompareIdempotencyKeysByBytes;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261225000100ClaimedDefaultsToFalse;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The contract of `rasuvaeff/idempotency` storages, as
 * `rasuvaeff/idempotency-testing` states it, against the table the bundled
 * migrations create: every group, since this storage expires records, takes
 * over stale claims and reports the fingerprint and the deadline of a claim.
 */
#[Test]
#[Covers(DbIdempotencyStorage::class)]
final class StorageContractTest
{
    #[ExpectNoAssertions]
    #[DataProvider('scenarioProvider')]
    public function meetsTheContract(StorageScenario $scenario): void
    {
        $scenario->run(fn(ClockInterface $clock): DbIdempotencyStorage => new DbIdempotencyStorage(
            db: $this->migratedDatabase(),
            clock: $clock,
            claimTtlSeconds: StorageContract::CLAIM_TTL_SECONDS,
            gcDivisor: 0,
        ));
    }

    /**
     * @return iterable<string, array{StorageScenario}>
     */
    public static function scenarioProvider(): iterable
    {
        foreach (self::scenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    /**
     * @return array<non-empty-string, StorageScenario>
     */
    public static function scenarios(): array
    {
        return [
            ...StorageContract::scenarios(),
            ...StorageContract::expiryScenarios(),
            ...StorageContract::takeoverScenarios(),
            ...StorageContract::fingerprintScenarios(),
            ...StorageContract::deadlineScenarios(),
        ];
    }

    private function migratedDatabase(): ConnectionInterface
    {
        $db = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $builder = new MigrationBuilder($db, new NullMigrationInformer());

        (new M260611000000CreateIdempotencyKeysTable())->up($builder);
        (new M260822000000AddBodyEncodingColumn())->up($builder);
        (new M261223000000WidenIdempotencyBody())->up($builder);
        (new M261225000000CompareIdempotencyKeysByBytes())->up($builder);
        (new M261225000100ClaimedDefaultsToFalse())->up($builder);

        return $db;
    }
}
