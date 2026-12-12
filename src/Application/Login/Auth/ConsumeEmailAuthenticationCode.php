<?php

declare(strict_types=1);

namespace App\Application\Login\Auth;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\EmailCodeEvents;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorCodeEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class ConsumeEmailAuthenticationCode
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[AsEventListener(event: EmailCodeEvents::VALID)]
    public function __invoke(TwoFactorCodeEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        if ($user->getEmailAuthCode() === null) {
            throw new InvalidTwoFactorCodeException();
        }

        $consumed = $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.authCode', 'NULL')
            ->where('u.id = :id AND u.authCode = :issuedCode AND u.deletedAt IS NULL')
            ->setParameter('id', $user->id)
            ->setParameter('issuedCode', $user->authCode)
            ->getQuery()
            ->execute();

        if ($consumed !== 1) {
            throw new InvalidTwoFactorCodeException();
        }

        $this->entityManager->refresh($user);
    }
}
