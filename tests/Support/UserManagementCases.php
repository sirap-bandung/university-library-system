<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;

final class UserManagementCases
{
    /** @return array<string, array{list<string>, bool, bool}> */
    public static function targets(): array
    {
        return [
            'student' => [[User::ROLE_STUDENT], false, true],
            'lecturer' => [[User::ROLE_LECTURER], false, true],
            'student and lecturer' => [[User::ROLE_STUDENT, User::ROLE_LECTURER], false, true],
            'explicit base role' => [['ROLE_USER', User::ROLE_STUDENT], false, true],
            'duplicate allowed role' => [[User::ROLE_STUDENT, User::ROLE_STUDENT], false, true],
            'student and staff' => [[User::ROLE_STUDENT, User::ROLE_STAFF], false, true],
            'student and admin' => [[User::ROLE_STUDENT, User::ROLE_ADMIN], false, false],
            'lecturer and admin' => [[User::ROLE_LECTURER, User::ROLE_ADMIN], false, false],
            'staff' => [[User::ROLE_STAFF], false, true],
            'admin' => [[User::ROLE_ADMIN], false, false],
            'unknown' => [['ROLE_UNKNOWN'], false, true],
            'student and unknown' => [[User::ROLE_STUDENT, 'ROLE_UNKNOWN'], false, true],
            'base role only' => [['ROLE_USER'], false, true],
            'no stored roles' => [[], false, true],
            'soft-deleted student' => [[User::ROLE_STUDENT], true, true],
        ];
    }

    /** @param list<string> $roles */
    public static function user(array $roles, bool $deleted = false, ?int $id = null): User
    {
        $user = new User($id);
        $user->roles = $roles;
        if ($deleted) {
            $user->setDeletedAt(new \DateTime('-1 day'));
        }

        return $user;
    }
}
