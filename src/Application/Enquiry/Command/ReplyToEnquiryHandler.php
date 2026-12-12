<?php

declare(strict_types=1);

namespace App\Application\Enquiry\Command;

use App\Entity\EnquiryReply;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReplyToEnquiryHandler
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(ReplyToEnquiryCommand $command): void
    {
        $reply = new EnquiryReply();
        $reply->content = $command->content;
        $reply->imageFilename = $command->imageFilename;
        $reply->enquiry = $command->enquiry;
        $reply->author = $command->author;
        $command->enquiry->replies->add($reply);

        if ($command->reopen) {
            $command->enquiry->status = 'new';
        }

        $this->entityManager->persist($reply);
        $this->entityManager->flush();
    }
}
