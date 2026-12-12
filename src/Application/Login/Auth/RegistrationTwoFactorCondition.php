<?php

declare(strict_types=1);

namespace App\Application\Login\Auth;

use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Condition\TwoFactorConditionInterface;

final class RegistrationTwoFactorCondition implements TwoFactorConditionInterface
{
    public const string VERIFIED_REGISTRATION = 'registration_email_verified';

    public function shouldPerformTwoFactorAuthentication(AuthenticationContextInterface $context): bool
    {
        return $context->getPassport()->getAttribute(self::VERIFIED_REGISTRATION) !== true;
    }
}
