<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\ClaimedDeadlineProvider;
use Rasuvaeff\Idempotency\ClaimedFingerprintProvider;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyStorage;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * @api
 */
final readonly class DbIdempotencyStorage implements IdempotencyStorage, ClaimedFingerprintProvider, ClaimedDeadlineProvider
{
    private string $table;

    private const int MIN_CLAIM_TTL_SECONDS = 1;

    private const int DEFAULT_GC_DIVISOR = 1000;

    private const int GC_DISABLED = 0;

    /**
     * The single draw that triggers a sweep. A constant rather than a literal so
     * the lower bound and the comparison can never drift apart.
     */
    private const int GC_HIT = 1;

    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * What the SQL comparisons of `expires_at` with "now" put after the
     * current second. A claim's `expires_at` ends in a random fraction (see
     * {@see self::claim()}), and as text `…00:01:00.482163` sorts after
     * `…00:01:00`: without this the claim would outlive its deadline by up to
     * a second.
     */
    private const string END_OF_SECOND = '.999999';

    private const int NONCE_MIN = 0;

    private const int NONCE_MAX = 999_999;

    /** MySQL and MariaDB: "Deadlock found when trying to get lock". */
    private const int MYSQL_DEADLOCK = 1213;
    private const int MYSQL_DUPLICATE_ENTRY = 1062;
    private const string PGSQL_UNIQUE_VIOLATION = '23505';

    /** PostgreSQL: `deadlock_detected`. */
    private const string PGSQL_DEADLOCK = '40P01';

    /**
     * @param non-empty-string $table
     * @param int $claimTtlSeconds Deadline for an in-flight claim: a claimed row older
     * than this is treated as stale (crashed process) and may be re-claimed.
     * @param int $gcDivisor Roughly one successful claim in `gcDivisor` also sweeps expired
     * rows. Nothing else ever removes them — an idempotency key is single-use, so the lazy
     * cleanup on `load()` practically never fires. `0` turns the sweep off for deployments
     * that call {@see self::deleteExpired()} from their own cron job instead.
     */
    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
        string $table = 'idempotency_keys',
        private int $claimTtlSeconds = 3600,
        private int $gcDivisor = self::DEFAULT_GC_DIVISOR,
    ) {
        if ($claimTtlSeconds < self::MIN_CLAIM_TTL_SECONDS) {
            throw new \InvalidArgumentException('Claim TTL seconds must be greater than 0');
        }

        if ($gcDivisor < self::GC_DISABLED) {
            throw new \InvalidArgumentException('GC divisor must not be negative');
        }

        // validation lives in the value object, so the storage and the bundled
        // migration cannot disagree about what a valid table name is
        $this->table = (new IdempotencyKeysTableName($table))->value;
    }

    #[\Override]
    public function load(IdempotencyKey $key): ?IdempotencyRecord
    {
        $row = (new Query($this->db))
            ->from($this->table)
            ->where(condition: ['key' => $key->value])
            ->one();

        if ($row === null) {
            return null;
        }

        /** @var array<array-key, mixed> $row */
        $mapper = new RecordRowMapper();

        if ($this->isClaimedRow(row: $row)) {
            if ($this->clock->now() >= $this->deadline(row: $row)) {
                $this->deleteExpiredRow(key: $key, claimed: true);
            }

            return null;
        }

        // before decoding: an expired row must go even when this version cannot read it
        if ($this->clock->now() >= $mapper->expiresAt(row: $row)) {
            $this->deleteExpiredRow(key: $key, claimed: false);

            return null;
        }

        return $mapper->map(row: $row);
    }

    /**
     * A pure read on the row `claim()` wrote, so the middleware can tell an
     * in-flight duplicate from a key reused with a different payload while the
     * original request is still being processed. Only an active claim answers;
     * a finished record has no claim to report, however fresh it is.
     */
    #[\Override]
    public function claimedFingerprint(IdempotencyKey $key): ?IdempotencyFingerprint
    {
        $fingerprint = (new Query($this->db))
            ->select(['fingerprint'])
            ->from($this->table)
            ->where(condition: ['and', ['key' => $key->value], ['claimed' => true]])
            ->scalar();

        return \is_string($fingerprint) && $fingerprint !== '' ? new IdempotencyFingerprint($fingerprint) : null;
    }

    /**
     * The deadline the in-flight claim's `expires_at` column holds — the same
     * read shape as {@see self::claimedFingerprint()}, one column over: a
     * claimed row answers, a finished record or an absent key does not. The
     * middleware turns the remaining seconds into the 409's `Retry-After`.
     */
    #[\Override]
    public function claimedDeadline(IdempotencyKey $key): ?\DateTimeImmutable
    {
        $row = (new Query($this->db))
            ->from($this->table)
            ->where(condition: ['and', ['key' => $key->value], ['claimed' => true]])
            ->one();

        if ($row === null) {
            return null;
        }

        /** @var array<array-key, mixed> $row */
        return $this->deadline(row: $row);
    }

    /**
     * The claim's token is the `expires_at` value this call wrote: the
     * deadline to the second, then six random digits as its fraction. The
     * deadline alone is not unique — a claim released and taken again within
     * one second would get the same one, and the receipt of the released
     * claim would then release or finish the new claim (#48). The fraction
     * tells them apart and the value is still a datetime. The token travels in
     * the returned claim — the storage keeps nothing, so one instance can
     * serve any number of concurrent requests.
     */
    #[\Override]
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim
    {
        $token = sprintf(
            '%s.%06d',
            $this->formatDateTime($this->clock->now()->modify("+{$this->claimTtlSeconds} seconds")),
            random_int(self::NONCE_MIN, self::NONCE_MAX),
        );

        $inserted = $this->insert([
            'key' => $key->value,
            'fingerprint' => $fingerprint->hash,
            'status_code' => 0,
            'headers' => '{}',
            'body' => '',
            'body_encoding' => RecordRowMapper::ENCODING_PLAIN,
            'expires_at' => $token,
            'claimed' => 1,
        ]);

        if (!$inserted) {
            return null;
        }

        $this->sweepAfterClaim();

        return new IdempotencyClaim(key: $key, fingerprint: $fingerprint, token: $token);
    }

    /**
     * Writes the response only into the claim it is handed.
     *
     * An unconditional upsert has no ownership predicate: after a takeover (the
     * claim deadline passed, a competitor deleted the stale row and claimed
     * fresh), the original handler's late store would overwrite the
     * replacement claim with a response its owner never wrote — and both
     * responses end up recorded, which is the duplication this package
     * exists to prevent. The update therefore matches `claimed = 1` and the
     * exact `expires_at` the claim carries — the same token
     * {@see self::release()} deletes by.
     *
     * When nothing matches, the claim row is gone (a takeover, or GC swept
     * it). The finished record is then written only into an absent key: the
     * INSERT either lands on the now-free key or loses the duplicate-key race
     * to a competitor's newer claim or record — which is left untouched, and
     * the answer is false.
     */
    #[\Override]
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool
    {
        if (!$claim->covers($record)) {
            throw new \InvalidArgumentException('Idempotency record does not belong to the claim');
        }

        $headers = $this->encodeHeaders($record->response->headers);
        [$body, $encoding] = $this->encodeBody($record->response->body);

        if ($this->fencedUpdate(record: $record, headers: $headers, body: $body, encoding: $encoding, token: $claim->token) > 0) {
            return true;
        }

        // false: a competitor's newer claim — or their stored record — owns
        // the key now. Overwriting it is exactly what this fence exists to
        // prevent.
        return $this->insert([
            'key' => $record->key->value,
            'fingerprint' => $record->fingerprint->hash,
            'status_code' => $record->response->statusCode,
            'headers' => $headers,
            'body' => $body,
            'body_encoding' => $encoding,
            'expires_at' => $this->formatDateTime($record->expiresAt),
            'claimed' => 0,
        ]);
    }

    /**
     * Deletes only the claim it is handed, and only while it is still that
     * claim: a late release from a previous owner carries an earlier deadline
     * and matches nothing — deleting whatever claim happens to sit under the
     * key is how a competitor's fresh claim used to disappear.
     */
    #[\Override]
    public function release(IdempotencyClaim $claim): bool
    {
        return $this->db->createCommand()->delete(
            table: $this->table,
            condition: [
                'and',
                ['key' => $claim->key->value],
                ['claimed' => true],
                ['expires_at' => $claim->token],
            ],
        )->execute() > 0;
    }

    public function deleteExpired(): int
    {
        return $this->db->createCommand()->delete(
            table: $this->table,
            condition: ['<=', 'expires_at', $this->formatDateTime($this->clock->now()) . self::END_OF_SECOND],
        )->execute();
    }

    /**
     * Inserts a row into a free key; false when the key is taken.
     *
     * The unique PK on `key` is the atomicity: a duplicate means the claim was
     * taken (or the response already stored) by someone else.
     *
     * So does a deadlock outside a transaction. When several requests find the
     * same expired claim, each deletes it and inserts its own, and InnoDB can
     * pick one of them as a deadlock victim (#49). The victim's statement did
     * nothing and a rival is taking the key: that is "taken", not a server
     * error. Inside the caller's transaction the database has rolled that
     * transaction back, so there the failure is passed on.
     *
     * @param array<string, int|string> $columns
     */
    private function insert(array $columns): bool
    {
        try {
            $this->db->createCommand()->insert(table: $this->table, columns: $columns)->execute();
        } catch (Exception $failure) {
            if ($this->isDuplicateKey($failure) || $this->lostToARival($failure)) {
                return false;
            }

            throw $failure;
        }

        return true;
    }

    /**
     * Told by the answer of the driver, not by IntegrityException: yiisoft/db
     * raises that for every SQLSTATE HY... too — a locked database, a lock wait
     * timeout, a lost connection — and none of them says that the key is taken.
     */
    private function isDuplicateKey(Exception $failure): bool
    {
        $errorInfo = $failure->errorInfo ?? [];

        return match ($this->db->getDriverName()) {
            'mysql' => ($errorInfo[1] ?? null) === self::MYSQL_DUPLICATE_ENTRY,
            'pgsql' => ($errorInfo[0] ?? null) === self::PGSQL_UNIQUE_VIOLATION,
            default => str_contains((string) ($errorInfo[2] ?? ''), 'UNIQUE constraint failed'),
        };
    }

    private function lostToARival(Exception $failure): bool
    {
        $errorInfo = $failure->errorInfo ?? [];
        $deadlock = ($errorInfo[1] ?? null) === self::MYSQL_DEADLOCK || ($errorInfo[0] ?? null) === self::PGSQL_DEADLOCK;

        return $deadlock && !$this->db->getTransaction() instanceof TransactionInterface;
    }

    /**
     * Deletes a row only while it is still the one the caller judged expired.
     *
     * An unconditional `DELETE ... WHERE key = :k` cannot tell a row it just read
     * as expired from a fresh one a competitor created in between, so at the TTL
     * boundary two requests could each delete the other's claim and both run the
     * handler — the very duplication this package prevents.
     */
    private function deleteExpiredRow(IdempotencyKey $key, bool $claimed): void
    {
        try {
            $this->db->createCommand()->delete(
                table: $this->table,
                condition: [
                    'and',
                    ['key' => $key->value],
                    ['claimed' => $claimed],
                    ['<=', 'expires_at', $this->formatDateTime($this->clock->now()) . self::END_OF_SECOND],
                ],
            )->execute();
        } catch (Exception $failure) {
            // a rival is removing the same row; whether it is gone yet does
            // not change the answer of load()
            if (!$this->lostToARival($failure)) {
                throw $failure;
            }
        }
    }

    /**
     * The deadline of a claim, without the random fraction its `expires_at`
     * carries: the claim ends when that second begins, not somewhere inside it.
     *
     * @param array<array-key, mixed> $row
     */
    private function deadline(array $row): \DateTimeImmutable
    {
        $expiresAt = (new RecordRowMapper())->expiresAt(row: $row);

        return $expiresAt->setTime((int) $expiresAt->format('G'), (int) $expiresAt->format('i'), (int) $expiresAt->format('s'));
    }

    /**
     * A failed sweep must not fail the claim that is already taken: the key would
     * stay claimed with nobody to process it. Inside a caller's transaction the
     * failure may have rolled the claim back or aborted the transaction, so there
     * the claim cannot be vouched for and the failure is passed on.
     */
    private function sweepAfterClaim(): void
    {
        try {
            $this->collectGarbage();
        } catch (Exception $failure) {
            if ($this->db->getTransaction() instanceof TransactionInterface) {
                throw $failure;
            }
        }
    }

    private function collectGarbage(): void
    {
        if ($this->gcDivisor === self::GC_DISABLED) {
            return;
        }

        if (random_int(self::GC_HIT, $this->gcDivisor) !== self::GC_HIT) {
            return;
        }

        $this->deleteExpired();
    }

    /**
     * JSON holds valid UTF-8 only, and a header value may be any bytes: a file
     * name in Latin-1, for one. Failing here would lose the response of a
     * request whose side effects are committed, so such headers go in as
     * base64 inside a JSON list, a shape plain headers never have.
     *
     * @param array<string, list<string>> $headers
     */
    private function encodeHeaders(array $headers): string
    {
        try {
            return json_encode(value: $headers, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return json_encode(
                value: [RecordRowMapper::ENCODING_BASE64, array_map(static fn(array $values): array => array_map(base64_encode(...), $values), $headers)],
                flags: JSON_THROW_ON_ERROR,
            );
        }
    }

    /**
     * A `text` column cannot hold what is not valid UTF-8: PostgreSQL rejects an
     * invalid byte sequence and the NUL byte outright. Failing here would fail a
     * request whose side effects are already committed, so a binary body is
     * base64-encoded and the row records that.
     *
     * @return array{string, string}
     */
    private function encodeBody(string $body): array
    {
        if (preg_match('//u', $body) === 1 && !str_contains($body, "\0")) {
            return [$body, RecordRowMapper::ENCODING_PLAIN];
        }

        return [base64_encode($body), RecordRowMapper::ENCODING_BASE64];
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function isClaimedRow(array $row): bool
    {
        return $this->toBool(value: $row['claimed'] ?? null);
    }

    private function toBool(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if (\is_int($value)) {
            return $value === 1;
        }

        if (\is_string($value)) {
            return in_array($value, ['1', 't', 'true'], strict: true);
        }

        return false;
    }

    private function formatDateTime(\DateTimeImmutable $dateTime): string
    {
        return $dateTime
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(self::DATETIME_FORMAT);
    }

    private function fencedUpdate(IdempotencyRecord $record, string $headers, string $body, string $encoding, string $token): int
    {
        return $this->db->createCommand()->update(
            table: $this->table,
            columns: [
                'status_code' => $record->response->statusCode,
                'headers' => $headers,
                'body' => $body,
                'body_encoding' => $encoding,
                'expires_at' => $this->formatDateTime($record->expiresAt),
                'claimed' => 0,
            ],
            condition: [
                'and',
                ['key' => $record->key->value],
                ['claimed' => true],
                ['expires_at' => $token],
            ],
        )->execute();
    }
}
