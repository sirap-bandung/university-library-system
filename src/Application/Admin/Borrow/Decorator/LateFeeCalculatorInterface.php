<?php

declare(strict_types=1);

namespace App\Application\Admin\Borrow\Decorator;

use App\Entity\Borrow;
use DateTimeImmutable;

interface LateFeeCalculatorInterface
{
    public function calculateExpectedFee(Borrow $borrow, ?DateTimeImmutable $asOf = null): string;

    public function calculateSettledFee(Borrow $borrow): string;

    public function calculateRemainingBalance(Borrow $borrow, ?DateTimeImmutable $asOf = null): string;
}
