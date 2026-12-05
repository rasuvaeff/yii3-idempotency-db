<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;
use Rasuvaeff\Yii3IdempotencyDb\DbIdempotencyStorage;
use Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim\IdempotentChargeMachine;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Deterministic simulation of paying clients, worker processes and the
 * database storage under `IdempotencyMiddleware`
 * (rasuvaeff/property-testing-sim): see `IdempotentChargeMachine`.
 */
#[Test]
#[Covers(DbIdempotencyStorage::class)]
final class IdempotentChargeSimulationTest
{
    #[Property(runs: 300)]
    public function eachPaymentIsChargedOnceAndAnsweredConsistently(RuleSequence $sequence): void
    {
        $machine = null;
        $sequence->run(static function () use (&$machine): IdempotentChargeMachine {
            return $machine = new IdempotentChargeMachine(
                respectClaimTtl: getenv('SIM_IGNORE_CLAIM_TTL') === false,
                storeFaults: getenv('SIM_NO_STORE_FAULTS') === false,
            );
        });
        \assert($machine instanceof IdempotentChargeMachine);
        $machine->drain();
        Assert::true(actual: true);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function eachPaymentIsChargedOnceAndAnsweredConsistentlyGenerators(): array
    {
        return ['sequence' => Gen::rules(IdempotentChargeMachine::class, minLength: 0, maxLength: (int) (getenv('SIM_MAX_LENGTH') ?: 30))];
    }
}
