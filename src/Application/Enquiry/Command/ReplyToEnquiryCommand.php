<?php

declare(strict_types=1);

namespace App\Application\Enquiry\Command;

use App\Entity\Enquiry;
use App\Entity\User;

final readonly class ReplyToEnquiryCommand
{
    public function __construct(
        public Enquiry $enquiry,
        public User $author,
        public string $content,
        public ?string $imageFilename = null,
        public bool $reopen = false,
    ) {
    }
}
