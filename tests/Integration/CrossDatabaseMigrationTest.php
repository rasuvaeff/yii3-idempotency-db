<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\IdempotencyTesting\StorageContract;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M260822000000AddBodyEncodingColumn;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261223000000WidenIdempotencyBody;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261225000000CompareIdempotencyKeysByBytes;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261225000100ClaimedDefaultsToFalse;
use Rasuvaeff\Yii3IdempotencyDb\Tests\Support\TestConnection;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Query\Query;

/**
 * The bundled migrations are otherwise only ever applied to SQLite, which
 * accepts DDL the other engines reject — a literal `DEFAULT` on a TEXT column
 * aborts `migrate:up` on MySQL with error 1101 and creates nothing. Runs only
 * when `IDEMPOTENCY_TEST_DB` names a live server; the ungated
 * `database-integration` matrix job in CI supplies both.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseMigrationTest
{
    private const int CONTENDERS = 6;

    private const int KEYS = 150;

    public function migrationsApplyAndRevertOnConfiguredDatabase(): void
    {
        $database = TestConnection::configured();

        if ($database === null) {
            Assert::true(\in_array(getenv('IDEMPOTENCY_TEST_DB'), [false, ''], strict: true));

            return;
        }

        $db = TestConnection::open($database);
        $db->open();

        try {
            $db->createCommand('DROP TABLE IF EXISTS idempotency_keys')->execute();

            $create = new M260611000000CreateIdempotencyKeysTable();
            $addEncoding = new M260822000000AddBodyEncodingColumn();
            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());

            $create->up($builder);
            $addEncoding->up($builder);
            $this->bodyIsWidenedOnceAndNeverNarrowed($database, $db, $builder);
            $this->keysCompareByBytesAfterTheMigration($database, $db, $builder);
            $this->claimedDefaultsToFalseAfterTheMigration($database, $db, $builder);

            // the runtime contract against the migrated table on a real
            // engine: claim writes the column the second migration added, so
            // this fails the moment the two migrations stop composing
            $now = new \DateTimeImmutable('2026-10-27 12:00:00');
            $clock = new readonly class ($now) implements ClockInterface {
                public function __construct(
                    private \DateTimeImmutable $now,
                ) {}

                #[\Override]
                public function now(): \DateTimeImmutable
                {
                    return $this->now;
                }
            };
            $storage = new DbIdempotencyStorage(db: $db, clock: $clock, gcDivisor: 0);

            $key = new IdempotencyKey(value: 'cross-db-key');
            $fingerprint = new IdempotencyFingerprint(hash: 'cross-db-hash');

            Assert::notNull($claim = $storage->claim(key: $key, fingerprint: $fingerprint));

            $stored = $storage->store(claim: $claim, record: IdempotencyRecord::restore(
                key: $key,
                fingerprint: $fingerprint,
                response: new IdempotencyResponse(
                    statusCode: 303,
                    headers: ['Location' => ['/guestbook?page=3']],
                    body: '{"ok":true}',
                ),
                expiresAt: $now->modify('+3600 seconds'),
            ));

            $loaded = $storage->load(key: $key);

            Assert::notNull($loaded);
            Assert::same($loaded->response->statusCode, 303);
            Assert::true($stored);

            // the ownership token is the expires_at the claim wrote, compared by the
            // engine: a claim that was replaced writes and releases nothing,
            // through one storage object as well as through two
            $fenced = new IdempotencyKey(value: 'cross-db-fenced');
            $late = $storage->claim(key: $fenced, fingerprint: $fingerprint);
            Assert::notNull($late);
            $db->createCommand()->delete('idempotency_keys', ['key' => 'cross-db-fenced'])->execute();
            $later = new DbIdempotencyStorage(
                db: $db,
                clock: new readonly class ($now->modify('+5 seconds')) implements ClockInterface {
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
            $owner = $later->claim(key: $fenced, fingerprint: $fingerprint);
            Assert::notNull($owner);
            $record = IdempotencyRecord::restore(
                key: $fenced,
                fingerprint: $fingerprint,
                response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'owner'),
                expiresAt: $now->modify('+3600 seconds'),
            );

            Assert::false($storage->store(claim: $late, record: $record));
            Assert::false($storage->release(claim: $late));
            Assert::null($storage->load(key: $fenced));
            Assert::true($storage->store(claim: $owner, record: $record));
            Assert::same($storage->load(key: $fenced)?->response->body, 'owner');
            Assert::false($storage->release(claim: $owner));
            Assert::same($loaded->response->headers, ['Location' => ['/guestbook?page=3']]);
            Assert::same($loaded->response->body, '{"ok":true}');

            // over the 65,535 bytes a MySQL `text` holds; binary, so base64 makes
            // it longer still (#44)
            $longBody = str_repeat("\xff", 70_000);
            $longKey = new IdempotencyKey(value: 'cross-db-long');
            Assert::notNull($claimLongKey = $storage->claim(key: $longKey, fingerprint: $fingerprint));
            $storage->store(claim: $claimLongKey, record: IdempotencyRecord::restore(
                key: $longKey,
                fingerprint: $fingerprint,
                response: new IdempotencyResponse(statusCode: 200, headers: [], body: $longBody),
                expiresAt: $now->modify('+3600 seconds'),
            ));
            Assert::true($storage->load(key: $longKey)?->response->body === $longBody);

            $addEncoding->down($builder);
            $create->down($builder);

            Assert::null($db->getTableSchema('idempotency_keys', true));
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS idempotency_keys')->execute();
            $db->close();
        }
    }

    private function bodyIsWidenedOnceAndNeverNarrowed(string $database, ConnectionInterface $db, MigrationBuilder $builder): void
    {
        $widen = new M261223000000WidenIdempotencyBody();
        $bodyType = static fn(): ?string => $db->getTableSchema('idempotency_keys', true)?->getColumn('body')?->getDbType();

        if ($database !== 'pgsql') {
            $db->createCommand('ALTER TABLE idempotency_keys MODIFY body MEDIUMTEXT NOT NULL')->execute();
            $widen->up($builder);
            Assert::same($bodyType(), 'mediumtext');
            $db->createCommand('ALTER TABLE idempotency_keys MODIFY body TEXT NOT NULL')->execute();
        }

        $widen->up($builder);
        $widen->down($builder);
        Assert::same($bodyType(), $database === 'pgsql' ? 'text' : 'longtext');
        Assert::true($db->getTableSchema('idempotency_keys', true)?->getColumn('body')?->isNotNull());
    }

    /**
     * On MySQL and MariaDB a `VARCHAR` compares by the server's collation, so
     * a request under `order-1` was answered with the response stored under
     * `Order-1` (#51). The migration is applied to a table that already holds
     * a row, a second run changes nothing, and it keeps the primary key.
     * Leaves the table empty with the column changed.
     */
    private function keysCompareByBytesAfterTheMigration(string $database, ConnectionInterface $db, MigrationBuilder $builder): void
    {
        $migration = new M261225000000CompareIdempotencyKeysByBytes();
        $now = new \DateTimeImmutable('2026-10-27 12:00:00');
        $storage = new DbIdempotencyStorage(db: $db, clock: $this->clockAt($now), gcDivisor: 0);
        $fingerprint = new IdempotencyFingerprint(hash: 'h');
        $collides = $database !== 'pgsql';

        $claim = $storage->claim(key: new IdempotencyKey('Order-1'), fingerprint: $fingerprint);
        Assert::notNull($claim);
        Assert::true($storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: new IdempotencyKey('Order-1'),
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'first'),
            expiresAt: $now->modify('+3600 seconds'),
        )));

        // before: on MySQL and MariaDB the other spelling reads the same row
        Assert::same($db->createCommand('SELECT COUNT(*) FROM idempotency_keys WHERE ' . $db->getQuoter()->quoteColumnName('key') . ' = :key', [':key' => 'order-1'])->queryScalar() > 0, $collides);

        $migration->up($builder);
        $migration->up($builder);
        $migration->down($builder);

        $schema = $db->getTableSchema('idempotency_keys', true);
        Assert::same($schema?->getColumn('key')?->getDbType(), $collides ? 'varbinary' : 'varchar');
        Assert::same($schema?->getColumn('key')?->getSize(), 255);
        Assert::same($schema?->getPrimaryKey(), ['key']);

        // after: the stored response is there, and only under its own spelling
        Assert::same($storage->load(key: new IdempotencyKey('Order-1'))?->response->body, 'first');
        Assert::null($storage->load(key: new IdempotencyKey('order-1')));
        Assert::notNull($storage->claim(key: new IdempotencyKey('order-1'), fingerprint: $fingerprint));

        $db->createCommand()->delete('idempotency_keys')->execute();
    }

    /**
     * The first migration asks for `DEFAULT FALSE`, and MySQL and MariaDB
     * create `bit(1) DEFAULT b'1'` (#50): a row inserted without the column
     * reads as a claim. After the migration it reads as a finished record on
     * every server.
     */
    private function claimedDefaultsToFalseAfterTheMigration(string $database, ConnectionInterface $db, MigrationBuilder $builder): void
    {
        $migration = new M261225000100ClaimedDefaultsToFalse();
        $insert = static fn(string $key): int => $db->createCommand()->insert('idempotency_keys', [
            'key' => $key,
            'fingerprint' => 'h',
            'headers' => '{}',
            'body' => '',
            'expires_at' => '2026-10-27 13:00:00',
        ])->execute();
        $claimed = static fn(string $key): bool => (new Query($db))
            ->from('idempotency_keys')
            ->where(['and', ['key' => $key], ['claimed' => true]])
            ->exists();

        $insert('before');
        Assert::same($claimed('before'), $database !== 'pgsql');

        $migration->up($builder);
        $migration->up($builder);
        $migration->down($builder);

        $insert('after');
        Assert::false($claimed('after'));
        Assert::true($db->getTableSchema('idempotency_keys', true)?->getColumn('claimed')?->isNotNull());

        $db->createCommand()->delete('idempotency_keys')->execute();
    }

    /**
     * The whole storage contract of `rasuvaeff/idempotency-testing` on the
     * configured server: the comparisons the fences rest on are made by the
     * engine, and they differ between engines.
     */
    public function storageMeetsTheContractOnTheConfiguredDatabase(): void
    {
        $database = TestConnection::configured();

        if ($database === null) {
            Assert::true(\in_array(getenv('IDEMPOTENCY_TEST_DB'), [false, ''], strict: true));

            return;
        }

        $db = $this->migrated($database);
        $passed = 0;

        try {
            foreach (StorageContractTest::scenarios() as $scenario) {
                $scenario->run(static function (ClockInterface $clock) use ($db): DbIdempotencyStorage {
                    $db->createCommand()->delete('idempotency_keys')->execute();

                    return new DbIdempotencyStorage(db: $db, clock: $clock, claimTtlSeconds: StorageContract::CLAIM_TTL_SECONDS, gcDivisor: 0);
                });
                $passed++;
            }
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS idempotency_keys')->execute();
            $db->close();
        }

        Assert::same($passed, 37);
    }

    /**
     * Every contender asks for every key at the same instant; each key goes
     * to exactly one of them and none of them fails.
     */
    public function aFreeKeyGoesToExactlyOneOfTheContenders(): void
    {
        $database = TestConnection::configured();

        if ($database === null) {
            Assert::true(\in_array(getenv('IDEMPOTENCY_TEST_DB'), [false, ''], strict: true));

            return;
        }

        $db = $this->migrated($database);

        try {
            $this->contend($database, '2026-01-01 00:00:00');
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS idempotency_keys')->execute();
            $db->close();
        }
    }

    /**
     * The same race over keys whose claims have just passed their deadline:
     * each contender reads the dead claim, removes it and claims. On MySQL the
     * contenders deadlock on the primary key here, and the one the server
     * picks as the victim used to die with error 1213 (#49).
     */
    public function aDeadClaimIsTakenOverByExactlyOneOfTheContenders(): void
    {
        $database = TestConnection::configured();

        if ($database === null) {
            Assert::true(\in_array(getenv('IDEMPOTENCY_TEST_DB'), [false, ''], strict: true));

            return;
        }

        $db = $this->migrated($database);

        try {
            $storage = new DbIdempotencyStorage(
                db: $db,
                clock: $this->clockAt(new \DateTimeImmutable('2026-01-01 00:00:00')),
                claimTtlSeconds: 60,
                gcDivisor: 0,
            );

            for ($i = 0; $i < self::KEYS; ++$i) {
                Assert::notNull($storage->claim(key: new IdempotencyKey(sprintf('key-%03d', $i)), fingerprint: new IdempotencyFingerprint(hash: 'h')));
            }

            $this->contend($database, '2026-01-01 00:01:01');
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS idempotency_keys')->execute();
            $db->close();
        }
    }

    private function contend(string $database, string $now): void
    {
        $startAt = (string) (microtime(as_float: true) + 1.5);
        $processes = [];
        $pipes = [];

        for ($contender = 0; $contender < self::CONTENDERS; ++$contender) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/claim-worker.php', $database, $now, (string) self::KEYS, $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$contender],
            );
            Assert::true(\is_resource($process));
            $processes[$contender] = $process;
        }

        $won = [];

        foreach ($processes as $contender => $process) {
            $output = (string) stream_get_contents($pipes[$contender][1]);
            $errors = (string) stream_get_contents($pipes[$contender][2]);
            Assert::same([proc_close($process), $errors], [0, '']);

            array_push($won, ...($output === '' ? [] : explode("\n", trim($output))));
        }

        $expected = [];

        for ($i = 0; $i < self::KEYS; ++$i) {
            $expected[] = sprintf('key-%03d', $i);
        }

        sort($won);

        Assert::same($won, $expected);
    }

    private function migrated(string $database): ConnectionInterface
    {
        $db = TestConnection::open($database);
        $db->open();
        $db->createCommand('DROP TABLE IF EXISTS idempotency_keys')->execute();
        $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());

        (new M260611000000CreateIdempotencyKeysTable())->up($builder);
        (new M260822000000AddBodyEncodingColumn())->up($builder);
        (new M261223000000WidenIdempotencyBody())->up($builder);
        (new M261225000000CompareIdempotencyKeysByBytes())->up($builder);
        (new M261225000100ClaimedDefaultsToFalse())->up($builder);

        return $db;
    }

    private function clockAt(\DateTimeImmutable $now): ClockInterface
    {
        return new readonly class ($now) implements ClockInterface {
            public function __construct(
                private \DateTimeImmutable $now,
            ) {}

            #[\Override]
            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }
}
