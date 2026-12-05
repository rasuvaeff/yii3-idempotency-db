<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim;

use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\Yii3Idempotency\ClaimedDeadlineProvider;
use Rasuvaeff\Yii3Idempotency\ClaimedFingerprintProvider;
use Rasuvaeff\Yii3Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Yii3Idempotency\IdempotencyKey;
use Rasuvaeff\Yii3Idempotency\IdempotencyRecord;
use Rasuvaeff\Yii3Idempotency\IdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;

/**
 * Routes every storage call through a one-shot fault point named after it,
 * keeping both optional capabilities the middleware probes with instanceof.
 */
final readonly class FaultyStorage implements IdempotencyStorage, ClaimedFingerprintProvider, ClaimedDeadlineProvider
{
    public function __construct(
        private DbIdempotencyStorage $inner,
        private Faults $faults,
    ) {}

    #[\Override]
    public function load(IdempotencyKey $key): ?IdempotencyRecord
    {
        return $this->faults->around('load', fn(): ?IdempotencyRecord => $this->inner->load($key));
    }

    #[\Override]
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): bool
    {
        return $this->faults->around('claim', fn(): bool => $this->inner->claim($key, $fingerprint));
    }

    #[\Override]
    public function store(IdempotencyRecord $record): void
    {
        $this->faults->around('store', function () use ($record): void {
            $this->inner->store($record);
        });
    }

    #[\Override]
    public function release(IdempotencyKey $key): void
    {
        $this->faults->around('release', function () use ($key): void {
            $this->inner->release($key);
        });
    }

    #[\Override]
    public function claimedFingerprint(IdempotencyKey $key): ?IdempotencyFingerprint
    {
        return $this->inner->claimedFingerprint($key);
    }

    #[\Override]
    public function claimedDeadline(IdempotencyKey $key): ?\DateTimeImmutable
    {
        return $this->inner->claimedDeadline($key);
    }
}
