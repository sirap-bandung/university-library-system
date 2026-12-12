<?php

declare(strict_types=1);

namespace App\Application\User\Account\EditAccount;

use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints as Assert;

#[AsFormType]
final class AccountEmailDto
{
    #[FormField(EmailType::class, ['trim' => true, 'label' => 'New email'])]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 254)]
    public string $email = '';

    #[FormField(PasswordType::class, ['attr' => ['autocomplete' => 'current-password']])]
    #[Assert\NotBlank]
    #[UserPassword]
    public string $currentPassword = '';
}
