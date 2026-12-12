<?php

declare(strict_types=1);

namespace App\Application\Admin\User;

use App\Application\Login\Register\UserRegistrationDto;
use App\Entity\User;

interface UserAdministrationInterface
{
    /** @return User|array<string, string> */
    public function create(UserRegistrationDto $details, string $role): User|array;

    public function updateUsername(User $user, string $username): bool;

    public function changeRole(User $user, string $role): void;

    public function block(User $user): void;
}
