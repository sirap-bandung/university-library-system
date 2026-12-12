<?php

declare(strict_types=1);

namespace App\Application\Login\Auth;

use App\Entity\User;
use DateInterval;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class EmailVerification
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private UriSigner $signer,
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
        $url = $this->urls->generate('app_verify_email', [
            'id' => $user->id,
            'email' => self::addressDigest($user),
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->mailer->send((new TemplatedEmail())
            ->from($this->sender)
            ->to($user->email)
            ->subject('Verify your library account email')
            ->htmlTemplate('email/verify_account.html.twig')
            ->context(['verification_url' => $this->signer->sign($url, new DateInterval('PT5M'))]));

    }

    public static function addressDigest(User $user): string
    {
        $nonce = $user->emailVerificationNonce;

        return hash('sha256', $nonce === null ? $user->email : $user->email."\0".$nonce);
    }
}
