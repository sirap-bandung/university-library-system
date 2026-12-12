<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\QueryBuilder;

final class StaffUserScope
{
    public function apply(QueryBuilder $qb, string $alias): void
    {
        $admin = $qb->createNamedParameter(json_encode(User::ROLE_ADMIN, JSON_THROW_ON_ERROR));
        $qb->andWhere("JSON_CONTAINS($alias.roles, $admin) = 0");
    }
}
