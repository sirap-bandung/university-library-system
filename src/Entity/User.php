<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\SoftDeleteable\Traits\SoftDeleteableEntity;
use Gedmo\Timestampable\Traits\TimestampableEntity;
use Override;
use Scheb\TwoFactorBundle\Model\Email\TwoFactorInterface as TwoFactorTotpInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface as TwoFactorEmailInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorEmailInterface, TwoFactorTotpInterface
{
    use SoftDeleteableEntity;
    use TimestampableEntity;

    private const int EMAIL_CODE_LIFETIME = 300;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id;

    #[ORM\Column(unique: true)]
    public string $username;

    #[ORM\Column(length: 254, unique: true)]
    public string $email;

    #[ORM\Column]
    public bool $emailVerified = false;

    #[ORM\Column(length: 32, nullable: true)]
    public ?string $emailVerificationNonce = null;

    #[ORM\Column(options: ['default' => true])]
    public bool $emailTwoFactorEnabled = true;

    #[ORM\Column(length: 254, nullable: true)]
    public ?string $pendingEmail = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $pendingEmailToken = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $pendingEmailExpiresAt = null;

    public function clearPendingEmail(): void
    {
        $this->pendingEmail = null;
        $this->pendingEmailToken = null;
        $this->pendingEmailExpiresAt = null;
    }

    #[ORM\Column(length: 255)]
    public string $password;

    /** @var array<string> */
    #[ORM\Column]
    public array $roles = [];

    #[ORM\Column(nullable: true)]
    public ?string $totpSecret = null;

    #[ORM\Column(nullable: true)]
    public ?string $authCode = null;

    #[ORM\OneToOne(targetEntity: LibraryCard::class, mappedBy: 'user', cascade: ['persist'], orphanRemoval: true)]
    public ?LibraryCard $libraryCard;

    /** @var Collection<int, Booking> */
    #[ORM\OneToMany(targetEntity: Booking::class, mappedBy: 'user', cascade: ['persist'], orphanRemoval: true)]
    public Collection $bookings;

    public function __construct(?int $id = null)
    {
        $this->id = $id;
        $this->bookings = new ArrayCollection();
    }

    #[Override]
    public function getPassword(): ?string
    {
        return $this->password;
    }

    #[Override]
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    #[Override]
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    #[Override]
    public function isEmailAuthEnabled(): bool
    {
        return $this->emailVerified && $this->emailTwoFactorEnabled;
    }

    #[Override]
    public function isTotpAuthenticationEnabled(): bool
    {
        return (bool)$this->totpSecret;
    }

    #[Override]
    public function getEmailAuthRecipient(): string
    {
        return $this->email;
    }

    #[Override]
    public function getEmailAuthCode(): ?string
    {
        return $this->authCode;
    }

    #[Override]
    public function setEmailAuthCode(string $authCode): void
    {
        $this->authCode = $authCode;
    }

    #[Override]
    public function getTotpAuthenticationUsername(): ?string
    {
        return $this->username;
    }

    #[Override]
    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        $period = 30;
        $digits = 6;
        return $this->isTotpAuthenticationEnabled()
            ? new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, $period, $digits)
            : null;
    }
}
