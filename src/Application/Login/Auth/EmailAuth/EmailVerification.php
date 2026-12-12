<?php

declare(strict_types=1);

namespace App\Application\Login\Auth\EmailAuth;

use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final readonly class EmailVerification
{
    public function __construct(
        private VerifyEmailHelperInterface $verifyEmail,
        private MailerInterface $mailer,
        #[Autowire(service: 'limiter.email_verification')]
        private RateLimiterFactoryInterface $limiter,
        #[Autowire(env: 'MAILER_ACCOUNT_EMAIL')]
        private string $sender,
    ) {
    }

    public function send(User $user): bool
    {
        if (!$this->limiter->create((string) $user->id)->consume()->isAccepted()) {
            return false;
        }

        $this->sendLink($user);

        return true;
    }

    public function sendLink(User $user): void
    {
        $signature = $this->verifyEmail->generateSignature(
            'app_verify_email',
            $this->verificationIdentifier($user),
            $user->email,
            ['id' => $user->id],
        );

        $this->mailer->send((new TemplatedEmail())
            ->from($this->sender)
            ->to($user->email)
            ->subject('Verify your library account email')
            ->htmlTemplate('email/verify_account.html.twig')
            ->context(['verification_url' => $signature->getSignedUrl()]));
    }

    public function isLinkValid(Request $request, User $user): bool
    {
        try {
            $this->verifyEmail->validateEmailConfirmationFromRequest($request, $this->verificationIdentifier($user), $user->email);
        } catch (VerifyEmailExceptionInterface) {
            return false;
        }

        return true;
    }

    private function verificationIdentifier(User $user): string
    {
        return $user->id.':'.$user->emailVerificationNonce;
    }
}
