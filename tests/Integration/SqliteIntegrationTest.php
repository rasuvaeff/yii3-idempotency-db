<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Exception\InvalidRecordRowException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

#[Test]
#[Covers(DbIdempotencyStorage::class)]
#[Covers(InvalidRecordRowException::class)]
final class SqliteIntegrationTest
{
    private ConnectionInterface $db;

    private ClockInterface $clock;

    private \DateTimeImmutable $now;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-06-11 12:00:00');
        $now = &$this->now;
        $this->clock = new class ($now) implements ClockInterface {
            public function __construct(
                private \DateTimeImmutable &$now,
            ) {}

            #[\Override]
            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };

        $driver = new SqliteDriver(dsn: 'sqlite::memory:');
        $schemaCache = new SchemaCache(psrCache: new MemorySimpleCache());
        $this->db = new SqliteConnection(driver: $driver, schemaCache: $schemaCache);
        $this->db->open();

        $this->db->createCommand(sql: '
            CREATE TABLE idempotency_keys (
                "key"        VARCHAR(255) PRIMARY KEY,
                fingerprint  VARCHAR(64)  NOT NULL,
                status_code  INTEGER      NOT NULL DEFAULT 0,
                headers      TEXT         NOT NULL,
                body         TEXT         NOT NULL,
                body_encoding VARCHAR(16) NOT NULL DEFAULT \'plain\',
                expires_at   VARCHAR(30)  NOT NULL,
                claimed      INTEGER      NOT NULL DEFAULT 0
            )
        ')->execute();
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->db->close();
    }

    public function loadReturnsNullForMissingKey(): void
    {
        $storage = $this->createStorage();

        $result = $storage->load(key: new IdempotencyKey(value: 'missing-key'));

        Assert::null($result);
    }

    public function claimInsertsRowAndReturnsTrue(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'order-123');
        $fingerprint = new IdempotencyFingerprint(hash: 'abc123');

        $result = $storage->claim(key: $key, fingerprint: $fingerprint);

        Assert::notNull($result);

        $row = $this->fetchRow('order-123');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'abc123');
        Assert::same((int) $row['claimed'], 1);
    }

    public function claimReturnsFalseForDuplicateKey(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'order-123');
        $fingerprint = new IdempotencyFingerprint(hash: 'abc123');

        $first = $storage->claim(key: $key, fingerprint: $fingerprint);
        $second = $storage->claim(key: $key, fingerprint: $fingerprint);

        Assert::notNull($first);
        Assert::null($second);
    }

    public function storeUpdatesRecord(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'order-123');
        $fingerprint = new IdempotencyFingerprint(hash: 'abc123');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);

        $record = IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(
                statusCode: 200,
                headers: ['Content-Type' => ['application/json']],
                body: '{"status":"ok"}',
            ),
            expiresAt: $this->now->modify('+3600 seconds'),
        );

        $storage->store(claim: $claim, record: $record);

        $row = $this->fetchRow('order-123');
        Assert::notNull($row);
        Assert::same((int) $row['status_code'], 200);
        Assert::same($row['body'], '{"status":"ok"}');
        Assert::same((int) $row['claimed'], 0);
    }

    public function headersJsonCannotHoldAreReplayedByteForByte(): void
    {
        $storage = $this->createStorage();
        $key = new IdempotencyKey(value: 'order-123');
        $fingerprint = new IdempotencyFingerprint(hash: 'abc123');
        $headers = ['Content-Disposition' => ["attachment; filename=\"caf\xE9.pdf\"", 'plain'], 'X-Id' => ['42']];
        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);

        Assert::true($storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 201, headers: $headers, body: 'pdf'),
            expiresAt: $this->now->modify('+3600 seconds'),
        )));

        Assert::same($storage->load($key)?->response->headers, $headers);
    }

    public function loadFiltersByKeyAmongMultipleRecords(): void
    {
        $storage = $this->createStorage();

        $keyA = new IdempotencyKey(value: 'multi-a');
        $fingerprintA = new IdempotencyFingerprint(hash: 'fp-a');
        $claimKeyA = $storage->claim(key: $keyA, fingerprint: $fingerprintA);
        $storage->store(claim: $claimKeyA, record: IdempotencyRecord::restore(
            key: $keyA,
            fingerprint: $fingerprintA,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'body-a'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $keyB = new IdempotencyKey(value: 'multi-b');
        $fingerprintB = new IdempotencyFingerprint(hash: 'fp-b');
        $claimKeyB = $storage->claim(key: $keyB, fingerprint: $fingerprintB);
        $storage->store(claim: $claimKeyB, record: IdempotencyRecord::restore(
            key: $keyB,
            fingerprint: $fingerprintB,
            response: new IdempotencyResponse(statusCode: 201, headers: [], body: 'body-b'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $loaded = $storage->load(key: $keyB);

        Assert::notNull($loaded);
        Assert::same($loaded->key->value, 'multi-b');
        Assert::same($loaded->response->body, 'body-b');
    }

    public function loadReturnsStoredRecord(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'order-456');
        $fingerprint = new IdempotencyFingerprint(hash: 'def456');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);

        $record = IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(
                statusCode: 201,
                headers: ['X-Request-Id' => ['req-1']],
                body: '{"id":1}',
            ),
            expiresAt: $this->now->modify('+3600 seconds'),
        );

        $storage->store(claim: $claim, record: $record);

        $loaded = $storage->load(key: $key);

        Assert::notNull($loaded);
        Assert::same($loaded->key->value, 'order-456');
        Assert::same($loaded->fingerprint->hash, 'def456');
        Assert::same($loaded->response->statusCode, 201);
        Assert::same($loaded->response->body, '{"id":1}');
        Assert::same($loaded->response->headers, ['X-Request-Id' => ['req-1']]);
    }

    public function loadReturnsNullForExpiredRecord(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'expired-key');
        $fingerprint = new IdempotencyFingerprint(hash: 'expired-hash');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);

        $record = IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(
                statusCode: 200,
                headers: [],
                body: 'old-response',
            ),
            expiresAt: $this->now->modify('-1 second'),
        );

        $storage->store(claim: $claim, record: $record);

        $this->now = $this->now->modify('+2 seconds');

        $loaded = $storage->load(key: $key);

        Assert::null($loaded);
        Assert::null($this->fetchRow('expired-key'));
    }

    public function releaseDeletesRecord(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'to-release');
        $fingerprint = new IdempotencyFingerprint(hash: 'release-hash');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->release(claim: $claim);

        $row = $this->fetchRow('to-release');
        Assert::null($row);
    }

    public function releaseDeletesOnlyMatchingKey(): void
    {
        $storage = $this->createStorage();

        $keyA = new IdempotencyKey(value: 'release-a');
        $claimKeyA = $storage->claim(key: $keyA, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        $keyB = new IdempotencyKey(value: 'release-b');
        $storage->claim(key: $keyB, fingerprint: new IdempotencyFingerprint(hash: 'h2'));

        $storage->release(claim: $claimKeyA);

        Assert::null($this->fetchRow('release-a'));
        Assert::notNull($this->fetchRow('release-b'));
    }

    public function releaseIsNoopForMissingKey(): void
    {
        $storage = $this->createStorage();

        Assert::false($storage->release(claim: new IdempotencyClaim(
            key: new IdempotencyKey(value: 'never-existed'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
            token: '2026-06-11 13:00:00',
        )));
    }

    public function usesCustomTableName(): void
    {
        $this->db->createCommand(sql: '
            CREATE TABLE custom_idempotency (
                "key"        VARCHAR(255) PRIMARY KEY,
                fingerprint  VARCHAR(64)  NOT NULL,
                status_code  INTEGER      NOT NULL DEFAULT 0,
                headers      TEXT         NOT NULL,
                body         TEXT         NOT NULL,
                body_encoding VARCHAR(16) NOT NULL DEFAULT \'plain\',
                expires_at   VARCHAR(30)  NOT NULL,
                claimed      INTEGER      NOT NULL DEFAULT 0
            )
        ')->execute();

        $storage = new DbIdempotencyStorage(
            db: $this->db,
            clock: $this->clock,
            table: 'custom_idempotency',
        );

        $key = new IdempotencyKey(value: 'custom-key');
        $fingerprint = new IdempotencyFingerprint(hash: 'custom-hash');

        $result = $storage->claim(key: $key, fingerprint: $fingerprint);

        Assert::notNull($result);
    }

    public function fullClaimStoreLoadCycle(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'cycle-123');
        $fingerprint = new IdempotencyFingerprint(hash: 'cycle-hash');

        $claimed = $storage->claim(key: $key, fingerprint: $fingerprint);
        Assert::notNull($claimed);

        $record = IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(
                statusCode: 200,
                headers: ['Content-Type' => ['application/json']],
                body: '{"result":"success"}',
            ),
            expiresAt: $this->now->modify('+3600 seconds'),
        );

        $storage->store(claim: $claimed, record: $record);

        $loaded = $storage->load(key: $key);

        Assert::notNull($loaded);
        Assert::true($loaded->key->equals($key));
        Assert::true($loaded->fingerprint->equals($fingerprint));
        Assert::same($loaded->response->statusCode, 200);
        Assert::same($loaded->response->body, '{"result":"success"}');
        Assert::same($loaded->response->headers, ['Content-Type' => ['application/json']]);
    }

    /**
     * A Post/Redirect/Get outcome: since the core's `cacheableRedirectStatuses`
     * (2.3.0) a `303 See Other` snapshot is stored like a success, and the row
     * must round-trip with its status and the `Location` header intact — the
     * storage persists any status and never has, but this pins the PRG shape
     * the core now relies on (rasuvaeff/yii3-idempotency#35).
     */
    public function aSeeOtherSnapshotRoundTripsWithItsLocationHeader(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'prg-303');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(
                statusCode: 303,
                headers: ['Location' => ['/guestbook?page=3']],
                body: '',
            ),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $row = $this->fetchRow('prg-303');
        Assert::notNull($row);
        Assert::same((int) $row['status_code'], 303);
        Assert::same((int) $row['claimed'], 0);

        $loaded = $storage->load(key: $key);

        Assert::notNull($loaded);
        Assert::same($loaded->response->statusCode, 303);
        Assert::same($loaded->response->headers, ['Location' => ['/guestbook?page=3']]);
        Assert::same($loaded->response->body, '');
    }

    public function loadReturnsNullForActiveClaimWithoutDeletingIt(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'in-flight');
        $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        Assert::null($storage->load(key: $key));
        Assert::notNull($this->fetchRow('in-flight'));
        Assert::null($storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1')));
    }

    public function claimedFingerprintReturnsFingerprintOfActiveClaim(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'in-flight');
        $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        $claimed = $storage->claimedFingerprint(key: $key);

        Assert::notNull($claimed);
        Assert::same($claimed->hash, 'h1');
    }

    public function claimedFingerprintIsNullForMissingKey(): void
    {
        $storage = $this->createStorage();

        Assert::null($storage->claimedFingerprint(key: new IdempotencyKey(value: 'missing-key')));
    }

    public function claimedFingerprintFiltersByTheQueriedKey(): void
    {
        $storage = $this->createStorage();

        $storage->claim(key: new IdempotencyKey(value: 'other'), fingerprint: new IdempotencyFingerprint(hash: 'h2'));

        Assert::null($storage->claimedFingerprint(key: new IdempotencyKey(value: 'in-flight')));
    }

    public function claimedFingerprintIsNullForStoredRecord(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'finished');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');
        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: ''),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        Assert::null($storage->claimedFingerprint(key: $key));
    }

    public function claimedFingerprintIsNullAfterRelease(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'released');
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));
        $storage->release(claim: $claim);

        Assert::null($storage->claimedFingerprint(key: $key));
    }

    public function claimedDeadlineReturnsDeadlineOfActiveClaim(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 1200);

        $key = new IdempotencyKey(value: 'in-flight');
        $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        $deadline = $storage->claimedDeadline(key: $key);

        Assert::notNull($deadline);
        Assert::same(
            $deadline->getTimestamp(),
            $this->now->modify('+1200 seconds')->getTimestamp(),
        );
    }

    public function claimedDeadlineFiltersByTheQueriedKey(): void
    {
        $storage = $this->createStorage();

        $storage->claim(key: new IdempotencyKey(value: 'other'), fingerprint: new IdempotencyFingerprint(hash: 'h2'));

        Assert::null($storage->claimedDeadline(key: new IdempotencyKey(value: 'in-flight')));
    }

    public function claimedDeadlineIsNullForMissingKey(): void
    {
        $storage = $this->createStorage();

        Assert::null($storage->claimedDeadline(key: new IdempotencyKey(value: 'missing-key')));
    }

    public function claimedDeadlineIsNullForStoredRecord(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'finished');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');
        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: ''),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        Assert::null($storage->claimedDeadline(key: $key));
    }

    public function claimedDeadlineIsNullAfterRelease(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'released');
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));
        $storage->release(claim: $claim);

        Assert::null($storage->claimedDeadline(key: $key));
    }

    public function staleClaimCanBeReclaimedAfterDeadline(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 60);

        $key = new IdempotencyKey(value: 'stale-claim');
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        $this->now = $this->now->modify('+61 seconds');

        Assert::null($storage->load(key: $key));
        Assert::null($this->fetchRow('stale-claim'));
        Assert::notNull($claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1')));
    }

    public function staleClaimAtExactDeadlineIsReclaimable(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 60);
        $key = new IdempotencyKey(value: 'edge-claim');
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        $this->now = $this->now->modify('+60 seconds');

        Assert::null($storage->load(key: $key));
        Assert::notNull($claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h2')));
    }

    public function allowsClaimTtlOfOne(): void
    {
        $storage = new DbIdempotencyStorage(db: $this->db, clock: $this->clock, claimTtlSeconds: 1);

        Assert::notNull($claim = $storage->claim(
            key: new IdempotencyKey(value: 'ttl-one'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        ));
    }

    public function claimRowStoresZeroStatusCode(): void
    {
        $this->createStorage()->claim(
            key: new IdempotencyKey(value: 'zero-status'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );

        $row = $this->fetchRow('zero-status');
        Assert::notNull($row);
        Assert::same((int) $row['status_code'], 0);
    }

    public function claimPropagatesNonIntegrityErrors(): void
    {
        $storage = new DbIdempotencyStorage(
            db: $this->db,
            clock: $this->clock,
            table: 'missing_table',
        );

        Expect::exception(\Throwable::class);

        $storage->claim(
            key: new IdempotencyKey(value: 'any'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );
    }

    public function storeInsertsWhenClaimRowIsGone(): void
    {
        $storage = $this->createStorage();

        $key = new IdempotencyKey(value: 'released-key');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $record = IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'ok'),
            expiresAt: $this->now->modify('+3600 seconds'),
        );

        Assert::true($storage->store(
            claim: new IdempotencyClaim(key: $key, fingerprint: $fingerprint, token: '2026-06-11 11:00:00'),
            record: $record,
        ));

        $loaded = $storage->load(key: $key);

        Assert::notNull($loaded);
        Assert::same($loaded->response->body, 'ok');

        // The inserted row is a finished record, not a claim.
        Assert::same((int) $this->fetchRow('released-key')['claimed'], 0);
    }

    /**
     * The write-side twin of the release fencing: after a takeover, the slow
     * original handler's late store must not overwrite the claim that replaced
     * it — an unconditional upsert would deliver both responses.
     */
    public function lateStoreAfterATakeoverKeepsTheReplacementClaim(): void
    {
        $key = new IdempotencyKey(value: 'late-store');
        $first = $this->createStorage(claimTtlSeconds: 60);
        $claimOfFirst = $first->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'first'));

        $this->now = $this->now->modify('+61 seconds');

        $second = $this->createStorage(claimTtlSeconds: 60);
        Assert::null($second->load(key: $key));
        Assert::notNull($claimOfSecond = $second->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'second')));

        $first->store(claim: $claimOfFirst, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'first'),
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'late'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        // The replacement claim is intact and still in flight.
        $row = $this->fetchRow('late-store');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'second');
        Assert::same((int) $row['claimed'], 1);
        Assert::same($row['body'], '');
    }

    /**
     * Same fence against a finished record: when the replacement owner has
     * already stored their response, the late store must lose the duplicate-key
     * race silently instead of rewriting history.
     */
    public function lateStoreDoesNotOverwriteAStoredRecord(): void
    {
        $key = new IdempotencyKey(value: 'late-vs-stored');
        $first = $this->createStorage(claimTtlSeconds: 60);
        $claimOfFirst = $first->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'first'));

        $this->now = $this->now->modify('+61 seconds');

        $second = $this->createStorage(claimTtlSeconds: 60);
        Assert::null($second->load(key: $key));
        Assert::notNull($claimOfSecond = $second->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'second')));
        $second->store(claim: $claimOfSecond, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'second'),
            response: new IdempotencyResponse(statusCode: 201, headers: [], body: 'replacement'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $first->store(claim: $claimOfFirst, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'first'),
            response: new IdempotencyResponse(statusCode: 500, headers: [], body: 'late'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $row = $this->fetchRow('late-vs-stored');
        Assert::notNull($row);
        Assert::same($row['body'], 'replacement');
        Assert::same((int) $row['status_code'], 201);
        Assert::same((int) $row['claimed'], 0);
    }

    /**
     * Two claims taken in the same second share an `expires_at` string, so a
     * store fence without the key predicate could rewrite another key's row.
     */
    public function lateStoreDoesNotCrossKeysSharingADeadline(): void
    {
        $keyA = new IdempotencyKey(value: 'shared-a');
        $keyB = new IdempotencyKey(value: 'shared-b');

        $storageA = $this->createStorage(claimTtlSeconds: 60);
        $storageB = $this->createStorage(claimTtlSeconds: 60);

        Assert::notNull($claimOfStorageAKeyA = $storageA->claim(key: $keyA, fingerprint: new IdempotencyFingerprint(hash: 'a')));
        Assert::notNull($claimOfStorageBKeyB = $storageB->claim(key: $keyB, fingerprint: new IdempotencyFingerprint(hash: 'b')));

        $this->now = $this->now->modify('+10 seconds');

        $storageA->store(claim: $claimOfStorageAKeyA, record: IdempotencyRecord::restore(
            key: $keyA,
            fingerprint: new IdempotencyFingerprint(hash: 'a'),
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'from-a'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        // B's claim — same deadline string, still in flight — is untouched.
        $rowB = $this->fetchRow('shared-b');
        Assert::notNull($rowB);
        Assert::same((int) $rowB['claimed'], 1);
        Assert::same($rowB['body'], '');

        $storageB->store(claim: $claimOfStorageBKeyB, record: IdempotencyRecord::restore(
            key: $keyB,
            fingerprint: new IdempotencyFingerprint(hash: 'b'),
            response: new IdempotencyResponse(statusCode: 201, headers: [], body: 'from-b'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        Assert::same($this->fetchRow('shared-a')['body'], 'from-a');
        Assert::same($this->fetchRow('shared-b')['body'], 'from-b');
    }

    /**
     * The fence's INSERT fallback is not only for a never-claimed key: when the
     * claim row itself was swept mid-flight (GC after the deadline, manual
     * cleanup), the finished record must still land.
     */
    public function storeInsertsAfterTheClaimRowWasSweptMidFlight(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 60);

        $key = new IdempotencyKey(value: 'swept-mid-flight');
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        // GC / an operator removed the row while the handler was running; the
        // request still holds its claim.
        $this->db->createCommand()->delete(table: 'idempotency_keys', condition: ['key' => 'swept-mid-flight'])->execute();

        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'survived'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $loaded = $storage->load(key: $key);

        Assert::notNull($loaded);
        Assert::same($loaded->response->body, 'survived');
    }

    /**
     * The record TTL defaults to the claim TTL, so a finished row can carry
     * the very `expires_at` the claim wrote — the `claimed` flag is what keeps
     * a second store from rewriting it through the fence.
     */
    public function aSecondStoreDoesNotRewriteTheFinishedRecord(): void
    {
        $key = new IdempotencyKey(value: 'double-store');
        $storage = $this->createStorage(claimTtlSeconds: 3600);
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));

        $recordOf = fn(string $body): \Rasuvaeff\Idempotency\IdempotencyRecord => IdempotencyRecord::restore(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: $body),
            expiresAt: $this->now->modify('+3600 seconds'),
        );

        Assert::true($storage->store(claim: $claim, record: $recordOf('first')));
        Assert::false($storage->store(claim: $claim, record: $recordOf('second')));

        Assert::same($this->fetchRow('double-store')['body'], 'first');
    }

    /**
     * A write that failed spent nothing: the retry the middleware makes after
     * a successful handler must still finish our own claim row (#37).
     */
    public function aFailedStoreKeepsTheFenceForTheRetry(): void
    {
        $key = new IdempotencyKey(value: 'retried-store');
        $storage = $this->createStorage(claimTtlSeconds: 3600);
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'h1'));
        $record = IdempotencyRecord::restore(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
            response: new IdempotencyResponse(statusCode: 201, headers: [], body: 'charged'),
            expiresAt: $this->now->modify('+3600 seconds'),
        );
        $this->db->getActivePdo()->exec(
            "CREATE TRIGGER refuse_update BEFORE UPDATE ON idempotency_keys BEGIN SELECT RAISE(ABORT, 'deadlock'); END",
        );

        $failure = null;

        try {
            $storage->store(claim: $claim, record: $record);
        } catch (\Throwable $caught) {
            $failure = $caught;
        }

        Assert::notNull($failure);
        Assert::string($failure->getMessage())->contains('deadlock');

        $this->db->getActivePdo()->exec('DROP TRIGGER refuse_update');
        $storage->store(claim: $claim, record: $record);

        $row = $this->fetchRow('retried-store');
        Assert::notNull($row);
        Assert::same((int) $row['claimed'], 0);
        Assert::same($row['body'], 'charged');
        Assert::same($storage->load(key: $key)?->response->statusCode, 201);
    }

    public function deleteExpiredRemovesOnlyExpiredRows(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 60);

        $storage->claim(
            key: new IdempotencyKey(value: 'old-claim'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );

        foreach (['old-record' => ['h2', '+30 seconds'], 'fresh-record' => ['h3', '+7200 seconds']] as $name => [$hash, $ttl]) {
            $key = new IdempotencyKey(value: $name);
            $fingerprint = new IdempotencyFingerprint(hash: $hash);
            $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
            Assert::notNull($claim);
            $storage->store(claim: $claim, record: IdempotencyRecord::restore(
                key: $key,
                fingerprint: $fingerprint,
                response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'ok'),
                expiresAt: $this->now->modify($ttl),
            ));
        }

        $this->now = $this->now->modify('+90 seconds');

        $deleted = $storage->deleteExpired();

        Assert::same($deleted, 2);
        Assert::null($this->fetchRow('old-claim'));
        Assert::null($this->fetchRow('old-record'));
        Assert::notNull($this->fetchRow('fresh-record'));
    }

    public function rejectsNonPositiveClaimTtl(): void
    {
        Expect::exception(\InvalidArgumentException::class);

        new DbIdempotencyStorage(
            db: $this->db,
            clock: $this->clock,
            claimTtlSeconds: 0,
        );
    }

    public function loadThrowsOnInvalidRowData(): void
    {
        $this->db->createCommand(sql: "
            INSERT INTO idempotency_keys (\"key\", fingerprint, status_code, headers, body, expires_at, claimed)
            VALUES ('bad-key', 'hash', 'not-a-number', '{}', 'body', '2026-06-12 00:00:00', 0)
        ")->execute();

        $storage = $this->createStorage();

        Expect::exception(InvalidRecordRowException::class);

        $storage->load(key: new IdempotencyKey(value: 'bad-key'));
    }

    /**
     * A row written in a format this version does not know, as after a
     * rollback: an error while it is live, and gone once it has expired.
     */
    public function loadRemovesAnExpiredRecordItCannotDecode(): void
    {
        $this->db->createCommand(sql: '
            INSERT INTO idempotency_keys ("key", fingerprint, status_code, headers, body, expires_at, claimed)
            VALUES (:key, :fingerprint, 200, :headers, :body, :expires_at, 0)
        ')->bindValues([
            ':key' => 'newer-format',
            ':fingerprint' => 'hash',
            ':headers' => 'v9:unknown',
            ':body' => 'body',
            ':expires_at' => $this->now->modify('+10 seconds')->format('Y-m-d H:i:s'),
        ])->execute();
        $storage = $this->createStorage();
        $key = new IdempotencyKey(value: 'newer-format');

        $refused = null;

        try {
            $storage->load(key: $key);
        } catch (InvalidRecordRowException $e) {
            $refused = $e;
        }
        Assert::notNull($refused);
        Assert::notNull($this->fetchRow('newer-format'));

        $this->now = $this->now->modify('+10 seconds');

        Assert::null($storage->load(key: $key));
        Assert::null($this->fetchRow('newer-format'));
        Assert::notNull($storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'hash')));
    }

    #[DataProvider('stringClaimedFlagProvider')]
    public function loadTreatsStringClaimedFlagAsActive(string $claimedValue): void
    {
        $this->db->createCommand(sql: '
            INSERT INTO idempotency_keys ("key", fingerprint, status_code, headers, body, expires_at, claimed)
            VALUES (:key, :fingerprint, :status_code, :headers, :body, :expires_at, :claimed)
        ')->bindValues([
            ':key' => 'str-claimed',
            ':fingerprint' => 'hash',
            ':status_code' => 200,
            ':headers' => '{}',
            ':body' => 'body',
            ':expires_at' => $this->now->modify('+3600 seconds')->format('Y-m-d H:i:s'),
            ':claimed' => $claimedValue,
        ])->execute();

        $storage = $this->createStorage();

        Assert::null($storage->load(key: new IdempotencyKey(value: 'str-claimed')));
        Assert::notNull($this->fetchRow('str-claimed'));
    }

    public static function stringClaimedFlagProvider(): iterable
    {
        yield 't' => ['t'];
        yield 'true' => ['true'];
    }

    public function releaseKeepsAClaimTakenOverAfterItWentStale(): void
    {
        // the fencing property: the deadline a claim wrote is its ownership
        // token, and a takeover necessarily writes a later one, so a release
        // arriving from the previous owner matches nothing
        $key = new IdempotencyKey(value: 'fenced');
        $first = $this->createStorage(claimTtlSeconds: 60);
        $claimOfFirst = $first->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'first'));

        $this->now = $this->now->modify('+61 seconds');

        $second = $this->createStorage(claimTtlSeconds: 60);
        Assert::null($second->load(key: $key));
        Assert::notNull($claimOfSecond = $second->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'second')));

        $first->release(claim: $claimOfFirst);

        $row = $this->fetchRow('fenced');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'second');
    }

    public function releaseOwnsNothingItDidNotClaim(): void
    {
        // a release carrying a token the row does not hold — a claim taken
        // earlier and since replaced — must not delete the claim whoever
        // holds the key now is working under
        $key = new IdempotencyKey(value: 'not-mine');
        $owner = $this->createStorage();
        $owner->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'owner'));

        Assert::false($this->createStorage()->release(claim: new IdempotencyClaim(
            key: $key,
            fingerprint: new IdempotencyFingerprint(hash: 'owner'),
            token: '2026-06-11 12:59:59',
        )));

        $row = $this->fetchRow('not-mine');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'owner');
    }

    public function releaseKeepsARecordWhoseTtlCoincidesWithTheClaimDeadline(): void
    {
        // claimTtlSeconds and the middleware's record TTL are both 3600 by
        // default, so a claim taken and a response stored within the same second
        // carry the SAME expires_at. The ownership token alone cannot tell those
        // two rows apart — only the `claimed` flag can, and without it a release
        // would delete a response already handed to the client.
        $key = new IdempotencyKey(value: 'coincide');
        $storage = $this->createStorage(claimTtlSeconds: 3600);
        $claim = $storage->claim(key: $key, fingerprint: new IdempotencyFingerprint(hash: 'mine'));

        // what a taking-over process would leave behind: a finished record whose
        // TTL deadline happens to equal our claim deadline
        $this->deleteRow('coincide');
        $this->insertRow(
            key: 'coincide',
            fingerprint: 'competitor',
            expiresAt: '2026-06-11 13:00:00',
            claimed: false,
            body: 'delivered',
        );

        $storage->release(claim: $claim);

        $row = $this->fetchRow('coincide');
        Assert::notNull($row);
        Assert::same($row['body'], 'delivered');
    }

    public function releaseKeepsAStoredRecord(): void
    {
        // a late release from a process whose claim was taken over must not
        // delete the response the taking-over process has already stored
        $storage = $this->createStorage();
        $key = new IdempotencyKey(value: 'stored-then-released');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'kept'),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $storage->release(claim: $claim);

        $loaded = $storage->load(key: $key);
        Assert::notNull($loaded);
        Assert::same($loaded->response->body, 'kept');
    }

    public function reapingAStaleClaimSparesTheClaimThatReplacedIt(): void
    {
        // the competitor wins the race between load()'s SELECT and its DELETE:
        // an unconditional "DELETE WHERE key = :k" would wipe its fresh claim
        // and let a second handler run
        $this->insertRow(key: 'takeover', fingerprint: 'stale', expiresAt: '2026-06-11 12:01:00', claimed: true);
        $this->insertRow(key: 'other-stale', fingerprint: 'other', expiresAt: '2026-06-11 12:01:00', claimed: true);

        $storage = $this->storageWithCompetitor(function (): void {
            $this->deleteRow('takeover');
            $this->insertRow(
                key: 'takeover',
                fingerprint: 'competitor',
                expiresAt: '2026-06-11 12:10:00',
                claimed: true,
            );
        });

        Assert::null($storage->load(key: new IdempotencyKey(value: 'takeover')));

        $row = $this->fetchRow('takeover');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'competitor');
        Assert::notNull($this->fetchRow('other-stale'));
    }

    public function reapingAStaleClaimSparesAFinishedRecord(): void
    {
        // the competitor finished while we were deciding: the row is no longer a
        // claim, so the reap of a claim must not touch it even though it is
        // expired by our reading of the clock
        $this->insertRow(key: 'finished', fingerprint: 'stale', expiresAt: '2026-06-11 12:01:00', claimed: true);

        $storage = $this->storageWithCompetitor(function (): void {
            $this->deleteRow('finished');
            $this->insertRow(
                key: 'finished',
                fingerprint: 'competitor',
                expiresAt: '2026-06-11 12:01:30',
                claimed: false,
                body: 'done',
            );
        });

        Assert::null($storage->load(key: new IdempotencyKey(value: 'finished')));

        $row = $this->fetchRow('finished');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'competitor');
    }

    public function reapingAnExpiredRecordSparesTheClaimThatReplacedIt(): void
    {
        // same race on the other branch of load(): the expired response is gone
        // and a new claim already sits in its place
        $this->insertRow(
            key: 'retried',
            fingerprint: 'old',
            expiresAt: '2026-06-11 12:01:00',
            claimed: false,
            body: 'old-response',
        );

        $storage = $this->storageWithCompetitor(function (): void {
            $this->deleteRow('retried');
            $this->insertRow(
                key: 'retried',
                fingerprint: 'competitor',
                expiresAt: '2026-06-11 12:10:00',
                claimed: true,
            );
        });

        Assert::null($storage->load(key: new IdempotencyKey(value: 'retried')));

        $row = $this->fetchRow('retried');
        Assert::notNull($row);
        Assert::same($row['fingerprint'], 'competitor');
        Assert::same((int) $row['claimed'], 1);
    }

    #[DataProvider('binaryBodyProvider')]
    public function storeAndLoadRoundTripABinaryBody(string $body): void
    {
        // a PDF or a ZIP is not valid UTF-8: PostgreSQL rejects it in a text
        // column, and the request whose side effects are already committed would
        // fail on the way out
        $storage = $this->createStorage();
        $key = new IdempotencyKey(value: 'binary-body');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: $body),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $row = $this->fetchRow('binary-body');
        Assert::notNull($row);
        Assert::same($row['body_encoding'], 'base64');
        Assert::same($row['body'], base64_encode($body));

        $loaded = $storage->load(key: $key);
        Assert::notNull($loaded);
        Assert::same($loaded->response->body, $body);
    }

    public static function binaryBodyProvider(): iterable
    {
        // each case must fail exactly one of the two checks, so neither can be
        // dropped without a test noticing
        yield 'invalid utf-8, no NUL' => ["\xFF\xFEbinary"];
        yield 'valid utf-8 with a NUL' => ["ok\x00tail"];
        yield 'both' => ["%PDF-1.4\x00\xFF\xFEbinary\x00tail"];
    }

    #[DataProvider('plainBodyProvider')]
    public function aTextBodyIsStoredVerbatim(string $body): void
    {
        $storage = $this->createStorage();
        $key = new IdempotencyKey(value: 'text-body');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: $body),
            expiresAt: $this->now->modify('+3600 seconds'),
        ));

        $row = $this->fetchRow('text-body');
        Assert::notNull($row);
        Assert::same($row['body_encoding'], 'plain');
        Assert::same($row['body'], $body);

        $loaded = $storage->load(key: $key);
        Assert::notNull($loaded);
        Assert::same($loaded->response->body, $body);
    }

    public static function plainBodyProvider(): iterable
    {
        yield 'ascii' => ['{"status":"ok"}'];
        yield 'multibyte utf-8' => ['{"город":"Москва","emoji":"🚀"}'];
        yield 'empty' => [''];
    }

    public function claimRowIsWrittenAsPlain(): void
    {
        $this->createStorage()->claim(
            key: new IdempotencyKey(value: 'claim-encoding'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );

        $row = $this->fetchRow('claim-encoding');
        Assert::notNull($row);
        Assert::same($row['body_encoding'], 'plain');
    }

    public function claimSweepsExpiredRowsWhenTheGcFires(): void
    {
        // nothing else collects them: an idempotency key is single-use, so the
        // lazy cleanup in load() practically never runs for a given key
        $this->insertRow(key: 'garbage', fingerprint: 'h0', expiresAt: '2026-06-11 11:00:00', claimed: false);

        $storage = $this->createStorage(gcDivisor: 1);

        Assert::notNull($claim = $storage->claim(
            key: new IdempotencyKey(value: 'sweeper'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        ));

        Assert::null($this->fetchRow('garbage'));
        Assert::notNull($this->fetchRow('sweeper'));
    }

    public function claimSweepsNothingWhenTheDrawMisses(): void
    {
        // the sweep is probabilistic: with a divisor this large the draw
        // realistically never hits, so an unconditional sweep shows up here
        $this->insertRow(key: 'garbage', fingerprint: 'h0', expiresAt: '2026-06-11 11:00:00', claimed: false);

        $storage = $this->createStorage(gcDivisor: PHP_INT_MAX);

        $storage->claim(
            key: new IdempotencyKey(value: 'sweeper'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );

        Assert::notNull($this->fetchRow('garbage'));
    }

    public function claimSweepsNothingWhenTheGcIsDisabled(): void
    {
        $this->insertRow(key: 'garbage', fingerprint: 'h0', expiresAt: '2026-06-11 11:00:00', claimed: false);

        $storage = $this->createStorage(gcDivisor: 0);

        $storage->claim(
            key: new IdempotencyKey(value: 'sweeper'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );

        Assert::notNull($this->fetchRow('garbage'));
    }

    public function aRefusedClaimSweepsNothing(): void
    {
        // the sweep rides on a successful claim only: a losing request is
        // already on the slow path and must not pay for a table scan too
        $this->insertRow(key: 'garbage', fingerprint: 'h0', expiresAt: '2026-06-11 11:00:00', claimed: false);

        $storage = $this->createStorage(gcDivisor: 1);
        $key = new IdempotencyKey(value: 'contended');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $this->insertRow(key: 'contended', fingerprint: 'h1', expiresAt: '2026-06-11 13:00:00', claimed: true);

        Assert::null($storage->claim(key: $key, fingerprint: $fingerprint));
        Assert::notNull($this->fetchRow('garbage'));
    }

    public function aFailedSweepDoesNotFailTheClaim(): void
    {
        $this->insertRow(key: 'garbage', fingerprint: 'h0', expiresAt: '2026-06-11 11:00:00', claimed: false);
        $this->makeDeletesFail();

        Assert::notNull($this->createStorage(gcDivisor: 1)->claim(
            key: new IdempotencyKey(value: 'sweeper'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        ));

        Assert::notNull($this->fetchRow('sweeper'));
        Assert::notNull($this->fetchRow('garbage'));
    }

    public function aFailedSweepInsideATransactionIsPassedOn(): void
    {
        $this->insertRow(key: 'garbage', fingerprint: 'h0', expiresAt: '2026-06-11 11:00:00', claimed: false);
        $this->makeDeletesFail();
        $this->db->beginTransaction();

        Expect::exception(Exception::class);

        $this->createStorage(gcDivisor: 1)->claim(
            key: new IdempotencyKey(value: 'sweeper'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );
    }

    public function storeLeavesAFinishedRowWithTheSameDeadlineAlone(): void
    {
        $storage = $this->createStorage();
        $key = new IdempotencyKey(value: 'finished');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');
        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);
        $this->db->createCommand()->update(
            table: 'idempotency_keys',
            columns: ['claimed' => 0, 'body' => 'theirs'],
            condition: ['key' => 'finished'],
        )->execute();

        $storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 201, headers: [], body: 'ours'),
            expiresAt: $this->now->modify('+60 seconds'),
        ));

        Assert::same($this->fetchRow('finished')['body'] ?? null, 'theirs');
    }

    public function rejectsNegativeGcDivisor(): void
    {
        Expect::exception(\InvalidArgumentException::class);

        new DbIdempotencyStorage(
            db: $this->db,
            clock: $this->clock,
            gcDivisor: -1,
        );
    }

    public function oneStorageObjectServingBothRequestsStillFencesTheLateOne(): void
    {
        // Swoole, ReactPHP, fibers: one storage object, two requests under one
        // key. The token travels in the claim, so the second claim cannot
        // replace what the first request will present (the per-instance map
        // of 3.x did exactly that).
        $storage = $this->createStorage(claimTtlSeconds: 60);
        $key = new IdempotencyKey(value: 'shared-object');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');
        $recordOf = fn(string $body): IdempotencyRecord => IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: $body),
            expiresAt: $this->now->modify('+3600 seconds'),
        );

        $late = $storage->claim(key: $key, fingerprint: $fingerprint);
        Assert::notNull($late);

        $this->now = $this->now->modify('+61 seconds');
        Assert::null($storage->load(key: $key));
        $owner = $storage->claim(key: $key, fingerprint: $fingerprint);
        Assert::notNull($owner);
        Assert::false($late->token === $owner->token);

        Assert::false($storage->store(claim: $late, record: $recordOf('late')));
        Assert::false($storage->release(claim: $late));

        $row = $this->fetchRow('shared-object');
        Assert::notNull($row);
        Assert::same((int) $row['claimed'], 1);
        Assert::same($row['body'], '');

        Assert::true($storage->store(claim: $owner, record: $recordOf('owner')));
        Assert::same($storage->load(key: $key)?->response->body, 'owner');
        Assert::false($storage->store(claim: $late, record: $recordOf('late again')));
        Assert::same($storage->load(key: $key)?->response->body, 'owner');
    }

    public function theTokenIsTheDeadlineWithARandomFraction(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 90);
        $key = new IdempotencyKey(value: 'token');
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');

        $claim = $storage->claim(key: $key, fingerprint: $fingerprint);

        Assert::notNull($claim);
        // the deadline to the second, then six random digits: the deadline
        // alone repeats when a key is released and claimed again within a second
        Assert::same(preg_match('/^2026-06-11 12:01:30\.\d{6}\z/', $claim->token), 1);
        Assert::same($claim->token, $this->fetchRow('token')['expires_at']);
        Assert::same($storage->claimedDeadline(key: $key)?->format('Y-m-d H:i:s.u'), '2026-06-11 12:01:30.000000');
        Assert::true($claim->key->equals($key));
        Assert::true($claim->fingerprint->equals($fingerprint));
    }

    public function releaseReportsWhetherTheClaimWasStillThere(): void
    {
        $storage = $this->createStorage();
        $claim = $storage->claim(
            key: new IdempotencyKey(value: 'release-twice'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );
        Assert::notNull($claim);

        Assert::true($storage->release(claim: $claim));
        Assert::null($this->fetchRow('release-twice'));
        Assert::false($storage->release(claim: $claim));
    }

    public function storeRejectsARecordOfAnotherClaim(): void
    {
        $storage = $this->createStorage();
        $claim = $storage->claim(
            key: new IdempotencyKey(value: 'mine'),
            fingerprint: new IdempotencyFingerprint(hash: 'h1'),
        );
        Assert::notNull($claim);

        try {
            $storage->store(claim: $claim, record: IdempotencyRecord::restore(
                key: new IdempotencyKey(value: 'someone-elses'),
                fingerprint: new IdempotencyFingerprint(hash: 'h1'),
                response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'x'),
                expiresAt: $this->now->modify('+3600 seconds'),
            ));
            Assert::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            Assert::same($exception->getMessage(), 'Idempotency record does not belong to the claim');
        }

        Assert::null($this->fetchRow('someone-elses'));
        Assert::same((int) $this->fetchRow('mine')['claimed'], 1);
    }

    /**
     * A token is unique in practice, but the fences do not lean on that: a
     * receipt acts only on the row of its own key, whatever other rows carry.
     */
    public function aReceiptActsOnlyOnTheRowOfItsOwnKey(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 90);
        $fingerprint = new IdempotencyFingerprint(hash: 'h1');
        $claim = $storage->claim(key: new IdempotencyKey(value: 'mine'), fingerprint: $fingerprint);
        Assert::notNull($claim);
        // another key's claim that happens to carry the same token
        $this->db->createCommand()->insert('idempotency_keys', [
            'key' => 'other',
            'fingerprint' => 'h1',
            'headers' => '{}',
            'body' => '',
            'expires_at' => $claim->token,
            'claimed' => 1,
        ])->execute();

        Assert::true($storage->store(claim: $claim, record: IdempotencyRecord::restore(
            key: new IdempotencyKey(value: 'mine'),
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(statusCode: 200, headers: [], body: 'done'),
            expiresAt: $this->now->modify('+3600 seconds'),
        )));
        Assert::same((int) ($this->fetchRow('other')['claimed'] ?? 0), 1);
        Assert::same($this->fetchRow('other')['body'] ?? null, '');

        $again = $storage->claim(key: new IdempotencyKey(value: 'again'), fingerprint: $fingerprint);
        Assert::notNull($again);
        $this->db->createCommand()->update('idempotency_keys', ['expires_at' => $again->token], ['key' => 'other'])->execute();

        Assert::true($storage->release(claim: $again));
        Assert::notNull($this->fetchRow('other'));
        Assert::null($this->fetchRow('again'));
    }

    /**
     * A finished record is not a claim even when its `expires_at` equals the
     * token of the receipt: release() leaves it alone.
     */
    public function aReceiptDoesNotReleaseAFinishedRecordThatCarriesItsToken(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 90);
        $claim = $storage->claim(key: new IdempotencyKey(value: 'done'), fingerprint: new IdempotencyFingerprint(hash: 'h1'));
        Assert::notNull($claim);
        $this->db->createCommand()->update('idempotency_keys', ['claimed' => 0], ['key' => 'done'])->execute();

        Assert::false($storage->release(claim: $claim));
        Assert::notNull($this->fetchRow('done'));
    }

    /**
     * A claim's `expires_at` ends in a random fraction, and the sweep compares
     * text: the claim is swept in the very second of its deadline, not a
     * second later.
     */
    public function theSweepRemovesAClaimInTheSecondOfItsDeadline(): void
    {
        $storage = $this->createStorage(claimTtlSeconds: 90);
        Assert::notNull($storage->claim(key: new IdempotencyKey(value: 'stale'), fingerprint: new IdempotencyFingerprint(hash: 'h1')));

        $this->now = $this->now->modify('+89 seconds');
        Assert::same($storage->deleteExpired(), 0);

        $this->now = $this->now->modify('+1 second');
        Assert::same($storage->deleteExpired(), 1);
    }

    private function makeDeletesFail(): void
    {
        // straight through PDO: the SQLite command splits a statement at the `;` in the trigger body
        Assert::instanceOf($this->db, SqliteConnection::class);
        $this->db->getActivePdo()->exec(
            "CREATE TRIGGER refuse_delete BEFORE DELETE ON idempotency_keys BEGIN SELECT RAISE(ABORT, 'refused'); END",
        );
    }

    private function createStorage(int $claimTtlSeconds = 3600, int $gcDivisor = 0): DbIdempotencyStorage
    {
        return new DbIdempotencyStorage(
            db: $this->db,
            clock: $this->clock,
            claimTtlSeconds: $claimTtlSeconds,
            gcDivisor: $gcDivisor,
        );
    }

    /**
     * A storage whose clock lets a competitor change the row between the SELECT
     * `load()` makes and the conditional DELETE it issues afterwards.
     */
    private function storageWithCompetitor(\Closure $competitor): DbIdempotencyStorage
    {
        $now = new \DateTimeImmutable('2026-06-11 12:05:00');

        return new DbIdempotencyStorage(
            db: $this->db,
            clock: new ScriptedClock(static function (int $call) use ($now, $competitor): \DateTimeImmutable {
                if ($call === 2) {
                    $competitor();
                }

                return $now;
            }),
            claimTtlSeconds: 60,
            gcDivisor: 0,
        );
    }

    private function insertRow(
        string $key,
        string $fingerprint,
        string $expiresAt,
        bool $claimed,
        string $body = '',
    ): void {
        $this->db->createCommand(sql: '
            INSERT INTO idempotency_keys ("key", fingerprint, status_code, headers, body, body_encoding, expires_at, claimed)
            VALUES (:key, :fingerprint, 200, \'{}\', :body, \'plain\', :expires_at, :claimed)
        ')->bindValues([
            ':key' => $key,
            ':fingerprint' => $fingerprint,
            ':body' => $body,
            ':expires_at' => $expiresAt,
            ':claimed' => $claimed ? 1 : 0,
        ])->execute();
    }

    private function deleteRow(string $key): void
    {
        $this->db->createCommand(sql: 'DELETE FROM idempotency_keys WHERE "key" = :key')
            ->bindValues([':key' => $key])
            ->execute();
    }

    private function fetchRow(string $key): ?array
    {
        $rows = $this->db->createCommand(sql: "
            SELECT * FROM idempotency_keys WHERE \"key\" = :key
        ")->bindValues([':key' => $key])->queryAll();

        if ($rows === []) {
            return null;
        }

        return $rows[0];
    }
}
