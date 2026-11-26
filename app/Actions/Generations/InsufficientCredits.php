<?php

namespace App\Actions\Generations;

use App\Support\Money;
use RuntimeException;

class InsufficientCredits extends RuntimeException
{
    public function __construct(public readonly int $balanceNano, public readonly int $requiredNano)
    {
        parent::__construct(sprintf(
            'This generation can cost up to %s but your balance is %s. Buy credits to continue.',
            Money::format($requiredNano),
            Money::format($balanceNano),
        ));
    }
}
