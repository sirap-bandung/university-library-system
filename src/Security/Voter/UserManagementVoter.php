<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, User|null>
 */
final class UserManagementVoter extends Voter
{
    public const string USER_LIST = 'USER_LIST';
    public const string USER_ADMIN = 'USER_ADMIN';
    public const string USER_VIEW = 'USER_VIEW';
    public const string USER_EDIT = 'USER_EDIT';
    public const string USER_BLOCK = 'USER_BLOCK';
    public const string USER_CREATE = 'USER_CREATE';
    public const string USER_CHANGE_ROLE = 'USER_CHANGE_ROLE';

    /** @return array<string, string> */
    public static function assignableRoleChoices(bool $admin): array
    {
        $choices = ['Student' => User::ROLE_STUDENT, 'Lecturer' => User::ROLE_LECTURER, 'Staff' => User::ROLE_STAFF];
        if ($admin) {
            $choices['Admin'] = User::ROLE_ADMIN;
        }

        return $choices;
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return match ($attribute) {
            self::USER_LIST, self::USER_ADMIN, self::USER_CREATE => $subject === null,
            self::USER_VIEW, self::USER_EDIT, self::USER_BLOCK, self::USER_CHANGE_ROLE => $subject instanceof User,
            default => false,
        };
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || $actor->getDeletedAt() !== null) {
            return false;
        }

        $roles = $actor->getRoles();
        if (in_array(User::ROLE_ADMIN, $roles, true)) {
            return $this->allowsAdmin($attribute, $actor, $subject);
        }

        return in_array(User::ROLE_STAFF, $roles, true)
            && $this->allowsStaff($attribute, $actor, $subject);
    }

    private function allowsAdmin(string $attribute, User $actor, ?User $target): bool
    {
        return match ($attribute) {
            self::USER_LIST, self::USER_ADMIN, self::USER_VIEW, self::USER_CREATE => true,
            self::USER_EDIT, self::USER_CHANGE_ROLE => $target !== null && $target->getDeletedAt() === null,
            self::USER_BLOCK => $target !== null && $this->canBlock($actor, $target),
            default => false,
        };
    }

    private function allowsStaff(string $attribute, User $actor, ?User $target): bool
    {
        if ($attribute === self::USER_LIST || $attribute === self::USER_CREATE) {
            return true;
        }

        if ($target === null || in_array(User::ROLE_ADMIN, $target->getRoles(), true)) {
            return false;
        }

        return match ($attribute) {
            self::USER_VIEW => true,
            self::USER_EDIT, self::USER_CHANGE_ROLE => $target->getDeletedAt() === null,
            self::USER_BLOCK => $this->canBlock($actor, $target),
            default => false,
        };
    }

    private function canBlock(User $actor, User $target): bool
    {
        return $target->getDeletedAt() === null
            && $actor !== $target
            && ($actor->id === null || $actor->id !== $target->id);
    }
}
