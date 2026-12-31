<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests\Support\Sim;

use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * A PDO statement whose execution is a fault point named after its first SQL
 * word. Installed with `PDO::ATTR_STATEMENT_CLASS`.
 */
final class FaultyStatement extends \PDOStatement
{
    protected function __construct(private readonly Faults $faults) {}

    #[\Override]
    public function execute(?array $params = null): bool
    {
        return $this->faults->around(
            strtoupper(explode(' ', $this->queryString, 2)[0]),
            fn(): bool => parent::execute($params),
        );
    }
}
