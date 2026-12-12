<?php

declare(strict_types=1);

namespace App\Application\User\Account;

use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\NotBlank;

#[AsFormType]
final class EmailTwoFactorPreferenceDto
{
    public function __construct(
        #[FormField(CheckboxType::class, ['required' => false, 'label' => 'Require an email code when I sign in'])]
        public bool $enabled,
    ) {
    }

    #[FormField(PasswordType::class, ['attr' => ['autocomplete' => 'current-password']])]
    #[NotBlank]
    #[UserPassword]
    public string $currentPassword = '';
}
