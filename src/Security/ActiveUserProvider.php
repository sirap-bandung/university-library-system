<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\EntityUserProvider;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;

/** @extends EntityUserProvider<User> */
final class ActiveUserProvider extends EntityUserProvider
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class, 'email');
    }

    #[\Override]
    public function loadUserByIdentifier(string $identifier, ?array $attributes = null): UserInterface
    {
        return $this->requireActive(parent::loadUserByIdentifier($identifier, $attributes));
    }

    #[\Override]
    public function refreshUser(UserInterface $user): UserInterface
    {
        return $this->requireActive(parent::refreshUser($user));
    }

    private function requireActive(UserInterface $user): User
    {
        if (!$user instanceof User || !$user->isActive()) {
            throw new UserNotFoundException();
        }

        return $user;
    }
}
