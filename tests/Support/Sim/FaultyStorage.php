<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim;

use Rasuvaeff\Idempotency\ClaimedDeadlineProvider;
use Rasuvaeff\Idempotency\ClaimedFingerprintProvider;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyStorage;
use Rasuvaeff\PropertyTesting\Sim\Faults;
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
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim
    {
        return $this->faults->around('claim', fn(): ?IdempotencyClaim => $this->inner->claim($key, $fingerprint));
    }

    #[\Override]
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool
    {
        return $this->faults->around('store', fn(): bool => $this->inner->store($claim, $record));
    }

    #[\Override]
    public function release(IdempotencyClaim $claim): bool
    {
        return $this->faults->around('release', fn(): bool => $this->inner->release($claim));
    }

    #[\Override]
    public function claimedFingerprint(IdempotencyKey $key): ?IdempotencyFingerprint
    {
        return $this->faults->around('claimedFingerprint', fn(): ?IdempotencyFingerprint => $this->inner->claimedFingerprint($key));
    }

    #[\Override]
    public function claimedDeadline(IdempotencyKey $key): ?\DateTimeImmutable
    {
        return $this->faults->around('claimedDeadline', fn(): ?\DateTimeImmutable => $this->inner->claimedDeadline($key));
    }
}
