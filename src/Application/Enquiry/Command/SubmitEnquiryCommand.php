<?php

declare(strict_types=1);

namespace App\Application\Enquiry\Command;

use App\Entity\Enquiry;
use App\Entity\User;

final readonly class SubmitEnquiryCommand
{
    public function __construct(
        public Enquiry $enquiry,
        public User $user,
        public ?string $imageFilename = null,
    ) {
    }
}
