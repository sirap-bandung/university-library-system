<?php

declare(strict_types=1);

namespace App\Application\Enquiry\Command;

use App\Entity\Enquiry;

final readonly class ChangeEnquiryStatusCommand
{
    public function __construct(
        public Enquiry $enquiry,
        public string $status,
    ) {
    }
}
