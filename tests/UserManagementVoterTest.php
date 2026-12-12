<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\User;
use App\Security\Voter\UserManagementVoter;
use App\Tests\Support\UserManagementCases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class UserManagementVoterTest extends TestCase
{
    #[DataProvider('permissions')]
    public function testPermission(TokenInterface $token, string $attribute, ?User $target, bool $allowed): void
    {
        self::assertSame(
            $allowed ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            (new UserManagementVoter())->vote($token, $target, [$attribute]),
        );
    }

    public static function permissions(): iterable
    {
        $voter = UserManagementVoter::class;
        $actors = [
            'anonymous' => [null, false, false],
            'foreign user' => [new InMemoryUser('foreign', null, [User::ROLE_ADMIN]), false, false],
            'student' => [UserManagementCases::user([User::ROLE_STUDENT], id: 1), false, false],
            'lecturer' => [UserManagementCases::user([User::ROLE_LECTURER], id: 1), false, false],
            'staff' => [UserManagementCases::user([User::ROLE_STAFF], id: 1), true, false],
            'admin' => [UserManagementCases::user([User::ROLE_ADMIN], id: 1), false, true],
            'staff and admin' => [UserManagementCases::user([User::ROLE_STAFF, User::ROLE_ADMIN], id: 1), true, true],
        ];

        foreach ($actors as $actorName => [$actor, $staff, $admin]) {
            // An unrelated token role must grant nothing and must not erase roles held by the entity.
            $token = $actor === null ? new NullToken() : new UsernamePasswordToken($actor, 'main', [User::ROLE_LECTURER]);
            yield "$actorName lists" => [$token, $voter::USER_LIST, null, $staff || $admin];
            yield "$actorName creates" => [$token, $voter::USER_CREATE, null, $staff || $admin];
            yield "$actorName can manage Admins" => [$token, $voter::USER_ADMIN, null, $admin];

            foreach (UserManagementCases::targets() as $targetName => [$roles, $deleted, $staffEligible]) {
                $target = UserManagementCases::user($roles, $deleted, 2);
                $mayView = $admin || ($staff && $staffEligible);
                yield "$actorName views $targetName" => [$token, $voter::USER_VIEW, $target, $mayView];
                yield "$actorName edits $targetName" => [$token, $voter::USER_EDIT, $target, $mayView && !$deleted];
                yield "$actorName blocks $targetName" => [$token, $voter::USER_BLOCK, $target, $mayView && !$deleted];
                yield "$actorName changes role of $targetName" => [$token, $voter::USER_CHANGE_ROLE, $target, $mayView && !$deleted];
            }

            if ($actor instanceof User) {
                $self = clone $actor;
                yield "$actorName views self" => [$token, $voter::USER_VIEW, $self, $admin || $staff];
                yield "$actorName edits self" => [$token, $voter::USER_EDIT, $self, $admin || $staff];
                yield "$actorName blocks self" => [$token, $voter::USER_BLOCK, $self, false];
                yield "$actorName changes own role" => [$token, $voter::USER_CHANGE_ROLE, $self, $admin || $staff];
            }
        }
    }

    public function testTokenOnlyAdminRoleDoesNotGrantPermissions(): void
    {
        $actor = UserManagementCases::user([User::ROLE_STUDENT], id: 1);
        $token = new UsernamePasswordToken($actor, 'main', [User::ROLE_ADMIN]);

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new UserManagementVoter())->vote($token, null, [UserManagementVoter::USER_LIST]),
        );
    }

    public function testVoterAbstainsForWrongSubjectsAndUnknownAttributes(): void
    {
        $voter = new UserManagementVoter();
        $target = new User(2);
        $token = new NullToken();

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $target, [UserManagementVoter::USER_LIST]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [UserManagementVoter::USER_VIEW]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['ROLE_ADMIN']));
    }
}
