<?php

declare(strict_types=1);

namespace App\Tests;

use App\Application\Admin\User\UserAdministrationInterface;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class UserAdministrationTest extends KernelTestCase
{
    public function testBlockingAndDemotingCannotRemoveTheLastActiveAdmin(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $manager->getConnection();
        $connection->beginTransaction();

        try {
            // Make the fixture independent of admins created by other tests.
            $connection->executeStatement(
                'UPDATE user SET blocked_at = CURRENT_TIMESTAMP WHERE JSON_CONTAINS(roles, ?) = 1',
                [json_encode(User::ROLE_ADMIN, JSON_THROW_ON_ERROR)],
            );
            $first = $this->admin($manager);
            $second = $this->admin($manager);
            $storage = self::getContainer()->get(TokenStorageInterface::class);
            $storage->setToken(new UsernamePasswordToken($first, 'main', $first->getRoles()));
            $administration = self::getContainer()->get(UserAdministrationInterface::class);
            $administration->block($second);
            self::assertNotNull($second->blockedAt);

            try {
                $administration->changeRole($first, User::ROLE_STAFF);
                self::fail('The last active Admin was demoted.');
            } catch (ConflictHttpException) {
                self::assertSame([User::ROLE_ADMIN], $first->roles);
            }
        } finally {
            $connection->rollBack();
        }
    }

    private function admin(EntityManagerInterface $manager): User
    {
        $user = new User();
        $user->username = 'last_admin_'.bin2hex(random_bytes(8));
        $user->email = $user->username.'@example.test';
        $user->password = 'unused';
        $user->roles = [User::ROLE_ADMIN];
        $user->libraryCard = null;
        $manager->persist($user);
        $manager->flush();

        return $user;
    }
}
