<?php

declare(strict_types=1);

namespace App\Application\User\Account\EditAccount;

use App\Application\Login\Auth\EmailAuth\EmailVerification;
use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class AccountEmailChange
{
    public const string EMAIL_IN_USE = 'This email is already in use.';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urls,
        private UserPasswordHasherInterface $hasher,
        private ResetPasswordRequestRepository $resetRequests,
        private EmailVerification $verification,
        #[Autowire(service: 'limiter.account_email_change')]
        private RateLimiterFactoryInterface $limiter,
        #[Autowire(env: 'MAILER_ACCOUNT_EMAIL')]
        private string $sender,
    ) {
    }

    public function request(User $user, AccountEmailDto $details): ?string
    {
        $email = $details->email;
        $token = bin2hex(random_bytes(32));
        $previousEmail = $user->email;

        try {
            $error = $this->storeRequest($user, $details, $token);
        } catch (UniqueConstraintViolationException) {
            $user->email = $previousEmail;

            return self::EMAIL_IN_USE;
        }
        if ($error !== null) {
            return $error;
        }

        try {
            if (!$user->emailVerified) {
                // The correction already consumed the per-account email change limit.
                $this->verification->sendLink($user);

                return null;
            }

            $this->mailer->send((new TemplatedEmail())
                ->from($this->sender)
                ->to($email)
                ->subject('Confirm your new library account email')
                ->htmlTemplate('email/confirm_account_email.html.twig')
                ->context(['confirmation_url' => $this->urls->generate(
                    'app_account_email_confirm', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL,
                )]));
        } catch (TransportExceptionInterface) {
            return 'The verification email could not be sent. Please request a new link.';
        }

        return null;
    }

    private function storeRequest(User $user, AccountEmailDto $details, string $token): ?string
    {
        return $this->entityManager->wrapInTransaction(function () use ($user, $details, $token): ?string {
            $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if (!$this->hasher->isPasswordValid($user, $details->currentPassword)) {
                return 'Your password changed. Sign in and try again.';
            }

            $email = $details->email;
            if ($this->emailUnavailable($user, $email)) {
                return self::EMAIL_IN_USE;
            }

            if (!$this->limiter->create((string) $user->id)->consume()->isAccepted()) {
                return 'Please wait a minute before requesting another email change.';
            }

            if (!$user->emailVerified) {
                $user->email = $email;
                $user->emailVerificationNonce = bin2hex(random_bytes(16));
                $user->authCode = null;
                $user->clearPendingEmail();
                $this->resetRequests->removeRequests($user);

                return null;
            }

            $user->pendingEmail = $email;
            $user->pendingEmailToken = $this->digest($user, $token);
            $user->pendingEmailExpiresAt = new \DateTimeImmutable('+5 minutes');

            return null;
        });
    }

    public function isPending(User $user, string $token): bool
    {
        return $user->pendingEmail !== null
            && $user->pendingEmailExpiresAt !== null
            && $user->pendingEmailExpiresAt > new \DateTimeImmutable()
            && $user->pendingEmailToken !== null
            && hash_equals($user->pendingEmailToken, $this->digest($user, $token));
    }

    public function confirm(User $user, string $token): bool
    {
        try {
            return $this->entityManager->wrapInTransaction(function () use ($user, $token): bool {
                $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
                if (!$this->isPending($user, $token) || $this->emailExists($user->pendingEmail)) {
                    return false;
                }

                $user->email = $user->pendingEmail;
                $user->emailVerified = true;
                $user->authCode = null;
                $user->clearPendingEmail();
                $this->resetRequests->removeRequests($user);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    private function digest(User $user, string $token): string
    {
        return hash('sha256', $token."\0".$user->email."\0".$user->pendingEmail);
    }

    private function emailExists(string $email): bool
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM user WHERE email = ?', [$email]) !== false;
    }

    public function emailUnavailable(User $user, string $email): bool
    {
        return strcasecmp($email, $user->email) === 0 || $this->emailExists($email);
    }
}
