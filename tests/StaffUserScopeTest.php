<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User;
use App\Security\StaffUserScope;
use App\Security\Voter\UserManagementVoter;
use App\Tests\Support\UserManagementCases;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class StaffUserScopeTest extends KernelTestCase
{
    public function testScopeReturnsExactlyTheTargetsStaffMayView(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $voter = new UserManagementVoter();
        $manager->beginTransaction();

        try {
            $targets = [];
            foreach (UserManagementCases::targets() as $name => [$roles, $deleted]) {
                $user = UserManagementCases::user($roles, $deleted);
                $user->username = 'scope_'.bin2hex(random_bytes(8));
                $user->email = $user->username.'@example.test';
                $user->password = 'unused';
                $user->libraryCard = null;
                $manager->persist($user);
                $targets[$name] = $user;
            }
            $manager->flush();

            // Include the actor among the targets, so parity also covers viewing oneself.
            $actor = $targets['staff'];
            self::assertSame([User::ROLE_STAFF], $actor->roles);
            $token = new UsernamePasswordToken($actor, 'main');
            $expectedIds = [];
            foreach ($targets as $target) {
                if (VoterInterface::ACCESS_GRANTED === $voter->vote($token, $target, [UserManagementVoter::USER_VIEW])) {
                    $expectedIds[] = $target->id;
                }
            }
            self::assertNotEmpty($expectedIds);

            // Compare the full account history, including soft-deleted targets.
            $manager->getFilters()->suspend('softdeleteable');
            try {
                $query = $manager->createQueryBuilder()
                    ->select('u.id')->from(User::class, 'u')
                    ->where('u.id IN (:fixtureIds)')
                    ->setParameter('fixtureIds', array_map(static fn (User $user): ?int => $user->id, $targets));
                (new StaffUserScope())->apply($query, 'u');

                self::assertEqualsCanonicalizing($expectedIds, $query->getQuery()->getSingleColumnResult());
            } finally {
                $manager->getFilters()->restore('softdeleteable');
            }
        } finally {
            $manager->rollback();
        }
    }
}
