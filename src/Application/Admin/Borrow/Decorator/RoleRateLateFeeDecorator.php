<?php

declare(strict_types=1);

namespace App\Application\Admin\Borrow\Decorator;

use App\Entity\Borrow;
use App\Entity\User;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\DecoratorPriority;

#[AsDecorator(decorates: BaseLateFeeCalculator::class)]
#[DecoratorPriority(10)]
final class RoleRateLateFeeDecorator implements LateFeeCalculatorInterface
{
    private const STUDENT_DAILY_RATE_CENTS = 50;   // RM 0.50/day
    private const LECTURER_DAILY_RATE_CENTS = 100; // RM 1.00/day

    public function __construct(
        private readonly LateFeeCalculatorInterface $inner,
    ) {
    }

    public function calculateExpectedFee(Borrow $borrow, ?DateTimeImmutable $asOf = null): string
    {
        $daysOverdue = $borrow->getDaysOverdue($asOf);
        if ($daysOverdue <= 0) {
            return '0.00';
        }

        $rateCents = $this->resolveDailyRateCents($borrow->user);
        $totalCents = $daysOverdue * $rateCents;

        return number_format($totalCents / 100, 2, '.', '');
    }

    public function calculateSettledFee(Borrow $borrow): string
    {
        return $this->inner->calculateSettledFee($borrow);
    }

    public function calculateRemainingBalance(Borrow $borrow, ?DateTimeImmutable $asOf = null): string
    {
        $expectedCents = BaseLateFeeCalculator::toCents($this->calculateExpectedFee($borrow, $asOf));
        $settledCents = BaseLateFeeCalculator::toCents($this->calculateSettledFee($borrow));
        $remainingCents = max(0, $expectedCents - $settledCents);

        return number_format($remainingCents / 100, 2, '.', '');
    }

    private function resolveDailyRateCents(User $user): int
    {
        if (in_array('ROLE_LECTURER', $user->getRoles(), true)) {
            return self::LECTURER_DAILY_RATE_CENTS;
        }

        return self::STUDENT_DAILY_RATE_CENTS;
    }
}
