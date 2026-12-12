<?php

declare(strict_types=1);

namespace App\Application\Enquiry\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SubmitEnquiryHandler
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(SubmitEnquiryCommand $command): void
    {
        $command->enquiry->user = $command->user;
        $command->enquiry->imageFilename = $command->imageFilename;
        $command->user->enquiries->add($command->enquiry);

        $this->entityManager->persist($command->enquiry);
        $this->entityManager->flush();
    }
}
