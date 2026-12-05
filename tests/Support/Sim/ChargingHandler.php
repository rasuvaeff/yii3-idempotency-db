<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\InFlight;

/**
 * A non-idempotent endpoint: each run charges once (the effect ledger) and
 * answers 201 with the charge number. It is "in flight" while paused in
 * `InFlight`; a request carrying `X-Sim-Fail` throws before charging, like a
 * downstream outage.
 */
final class ChargingHandler implements RequestHandlerInterface
{
    private int $charges = 0;

    public function __construct(
        private readonly EffectLedger $charged,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        InFlight::pause();

        if ($request->hasHeader('X-Sim-Fail')) {
            throw new \RuntimeException('Payment provider unavailable');
        }

        $key = $request->getHeaderLine('Idempotency-Key');
        $this->charged->record($key);
        $factory = new Psr17Factory();

        return $factory->createResponse(201)->withBody($factory->createStream('charge #' . ++$this->charges . ' for ' . $key));
    }
}
