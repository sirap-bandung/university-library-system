<?php

declare(strict_types=1);

namespace App\Application\Admin\Borrow\Strategy;

use App\Entity\Borrow;
use App\Entity\User;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem('app.borrow.late_fee_strategy', priority: 0)]
final class DefaultLateFeeStrategy implements LateFeeStrategyInterface
{
    private const int CENTS_PER_DAY = 50;

    public function supports(User $user): bool
    {
        return true;
    }

    public function calculateExpectedFee(Borrow $borrow, ?DateTimeImmutable $asOf = null): string
    {
        $daysOverdue = $borrow->getDaysOverdue($asOf);
        if ($daysOverdue <= 0) {
            return '0.00';
        }

        return number_format(($daysOverdue * self::CENTS_PER_DAY) / 100, 2, '.', '');
    }
}
