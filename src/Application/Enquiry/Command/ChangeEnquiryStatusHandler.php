<?php

declare(strict_types=1);

namespace App\Application\Enquiry\Command;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ChangeEnquiryStatusHandler
{
    private const array ALLOWED_STATUSES = ['new', 'in progress', 'resolved'];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(ChangeEnquiryStatusCommand $command): void
    {
        if (!in_array($command->status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid enquiry status.');
        }

        $command->enquiry->status = $command->status;
        $this->entityManager->flush();
    }
}
