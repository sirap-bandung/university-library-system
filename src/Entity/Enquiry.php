<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Enquiry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id;

    #[ORM\Column(length: 255)]
    public string $subject;

    #[ORM\Column(type: 'text')]
    public string $content;

    #[ORM\Column]
    public DateTimeImmutable $submittedAt;

    #[ORM\Column(length: 32)]
    public string $status = 'new';

    #[ORM\Column(length: 100)]
    public string $category;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'enquiries')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    public User $user;

    public function __construct(?int $id = null)
    {
        $this->id = $id;
        $this->submittedAt = new DateTimeImmutable();
    }
}
