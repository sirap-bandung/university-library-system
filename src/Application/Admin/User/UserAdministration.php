<?php

declare(strict_types=1);

namespace App\Application\Admin\User;

use App\Application\Login\Register\UserRegistration;
use App\Application\Login\Register\UserRegistrationDto;
use App\Application\User\Account\EditAccount\AccountDetailsUpdater;
use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal implementation. Administrative callers use the protected interface. */
final readonly class UserAdministration implements UserAdministrationInterface
{
    public function __construct(
        private UserRegistration $registration,
        private AccountDetailsUpdater $detailsUpdater,
        private EntityManagerInterface $entityManager,
        private ResetPasswordRequestRepository $resetRequests,
    ) {
    }

    #[\Override]
    public function create(UserRegistrationDto $details, string $role): User|array
    {
        $result = $this->registration->register($details);
        if ($result instanceof User && $role !== User::ROLE_STUDENT) {
            $result->roles = [$role];
            $this->entityManager->flush();
        }

        return $result;
    }

    #[\Override]
    public function updateUsername(User $user, string $username): bool
    {
        return $this->detailsUpdater->updateUsername($user, $username);
    }

    #[\Override]
    public function changeRole(User $user, string $role): void
    {
        if ($role !== User::ROLE_ADMIN) {
            $this->requireAnotherAdmin($user);
        }

        $user->roles = [$role];
        $this->entityManager->flush();
    }

    #[\Override]
    public function block(User $user): void
    {
        $this->requireAnotherAdmin($user);
        $user->blockedAt = Clock::get()->now();
        $user->authCode = null;
        $user->clearPendingEmail();
        $this->resetRequests->removeRequests($user);
        $this->entityManager->flush();
    }

    private function requireAnotherAdmin(User $target): void
    {
        if (!in_array(User::ROLE_ADMIN, $target->getRoles(), true)) {
            return;
        }

        $otherAdmin = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM user WHERE id <> ? AND deleted_at IS NULL AND blocked_at IS NULL AND JSON_CONTAINS(roles, ?) = 1 ORDER BY id LIMIT 1 FOR UPDATE',
            [$target->id, json_encode(User::ROLE_ADMIN, JSON_THROW_ON_ERROR)],
        );
        if ($otherAdmin === false) {
            throw new ConflictHttpException('At least one active Administrator must remain.');
        }
    }
}
