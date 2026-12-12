<?php

declare(strict_types=1);

namespace App\Application\Login\Auth\Constraints;

use Attribute;
use Override;
use Symfony\Component\Validator\Constraints as Assert;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Password extends Assert\Compound
{
    #[Override]
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\Length(
                min: 10,
                minMessage: 'Your password should be at least {{ limit }} characters.',
            ),
        ];
    }
}
