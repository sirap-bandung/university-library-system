<?php

declare(strict_types=1);

namespace App\Application\Admin\Borrow\Decorator;

use App\Entity\Borrow;
use DateTimeImmutable;

final class BaseLateFeeCalculator implements LateFeeCalculatorInterface
{
    private const DEFAULT_DAILY_RATE_CENTS = 50; // RM 0.50

    public function calculateExpectedFee(Borrow $borrow, ?DateTimeImmutable $asOf = null): string
    {
        $daysOverdue = $borrow->getDaysOverdue($asOf);
        if ($daysOverdue <= 0) {
            return '0.00';
        }

        $totalCents = $daysOverdue * self::DEFAULT_DAILY_RATE_CENTS;

        return number_format($totalCents / 100, 2, '.', '');
    }

    public function calculateSettledFee(Borrow $borrow): string
    {
        return $borrow->getSettledLateFeeTotal();
    }

    public function calculateRemainingBalance(Borrow $borrow, ?DateTimeImmutable $asOf = null): string
    {
        $expectedCents = self::toCents($this->calculateExpectedFee($borrow, $asOf));
        $settledCents = self::toCents($this->calculateSettledFee($borrow));
        $remainingCents = max(0, $expectedCents - $settledCents);

        return number_format($remainingCents / 100, 2, '.', '');
    }

    public static function toCents(string $amount): int
    {
        $clean = trim($amount);
        if ($clean === '' || !is_numeric($clean)) {
            return 0;
        }

        $parts = explode('.', $clean, 2);
        $ringgit = (int) $parts[0];
        $senStr = str_pad(substr($parts[1] ?? '0', 0, 2), 2, '0');
        $sen = (int) $senStr;

        return $ringgit >= 0
            ? ($ringgit * 100) + $sen
            : ($ringgit * 100) - $sen;
    }
}
