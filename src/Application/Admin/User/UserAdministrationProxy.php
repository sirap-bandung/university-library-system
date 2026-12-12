<?php

declare(strict_types=1);

namespace App\Application\Admin\User;

use App\Application\Login\Register\UserRegistrationDto;
use App\Entity\User;
use App\Security\Voter\UserManagementVoter;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[AsAlias(UserAdministrationInterface::class)]
final readonly class UserAdministrationProxy implements UserAdministrationInterface
{
    public function __construct(
        private UserAdministration $administration,
        private EntityManagerInterface $entityManager,
        private AuthorizationCheckerInterface $authorization,
        private Security $security,
    ) {
    }

    #[\Override]
    public function create(UserRegistrationDto $details, string $role): User|array
    {
        return $this->authorized(UserManagementVoter::USER_CREATE, null, function () use ($details, $role): User|array {
            $this->requireAssignableRole($role);

            return $this->administration->create($details, $role);
        });
    }

    #[\Override]
    public function updateUsername(User $user, string $username): bool
    {
        return $this->authorized(UserManagementVoter::USER_EDIT, $user, fn (): bool => $this->administration->updateUsername($user, $username));
    }

    #[\Override]
    public function changeRole(User $user, string $role): void
    {
        $this->authorized(UserManagementVoter::USER_CHANGE_ROLE, $user, function () use ($user, $role): void {
            $this->requireAssignableRole($role);
            $this->administration->changeRole($user, $role);
        });
    }

    #[\Override]
    public function block(User $user): void
    {
        $this->authorized(UserManagementVoter::USER_BLOCK, $user, fn () => $this->administration->block($user));
    }

    /** @template T @param callable(): T $operation @return T */
    private function authorized(string $attribute, ?User $target, callable $operation): mixed
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || !$this->authorization->isGranted('IS_AUTHENTICATED_FULLY')) {
            throw new AccessDeniedException();
        }

        $connection = $this->entityManager->getConnection();

        return $connection->transactional(function () use ($connection, $actor, $target, $attribute, $operation): mixed {
            // These operations retain every user row. Lock the oldest row first so
            // block and demotion decisions cannot run against different Admin snapshots.
            $connection->fetchOne('SELECT id FROM user ORDER BY id LIMIT 1 FOR UPDATE');
            $this->entityManager->refresh($actor, LockMode::PESSIMISTIC_WRITE);
            if ($target !== null && $actor !== $target) {
                $this->entityManager->refresh($target, LockMode::PESSIMISTIC_WRITE);
            }
            if (!$this->authorization->isGranted($attribute, $target)) {
                throw new AccessDeniedException();
            }

            return $operation();
        });
    }

    private function requireAssignableRole(string $role): void
    {
        if (!in_array($role, UserManagementVoter::assignableRoleChoices($this->authorization->isGranted(UserManagementVoter::USER_ADMIN)), true)) {
            throw new AccessDeniedException();
        }
    }
}
