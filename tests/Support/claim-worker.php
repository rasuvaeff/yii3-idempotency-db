<?php

declare(strict_types=1);

/**
 * One contender of the parallel-claim test: for every key it reads, then
 * claims, the way the middleware does, and prints the keys it won, one a line.
 *
 * Arguments: the server (`mysql`, `mariadb`, `pgsql`), the moment its clock
 * shows, how many keys, start time (a Unix timestamp every contender waits
 * for).
 */

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Tests\Support\TestConnection;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $database, $now, $keys, $startAt] = $argv;

$storage = new DbIdempotencyStorage(
    db: TestConnection::open($database),
    clock: new readonly class (new DateTimeImmutable($now, new DateTimeZone('UTC'))) implements ClockInterface {
        public function __construct(
            private DateTimeImmutable $now,
        ) {}

        #[\Override]
        public function now(): DateTimeImmutable
        {
            return $this->now;
        }
    },
    claimTtlSeconds: 60,
    gcDivisor: 0,
);
$fingerprint = new IdempotencyFingerprint(hash('sha256', 'payload'));

time_sleep_until((float) $startAt);

for ($i = 0; $i < (int) $keys; ++$i) {
    $key = new IdempotencyKey(sprintf('key-%03d', $i));
    $storage->load($key);

    if ($storage->claim($key, $fingerprint) instanceof IdempotencyClaim) {
        echo $key->value, "\n";
    }
}
