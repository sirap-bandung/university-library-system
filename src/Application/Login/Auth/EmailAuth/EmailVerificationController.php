<?php

declare(strict_types=1);

namespace App\Application\Login\Auth\EmailAuth;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/verify-email')]
final class EmailVerificationController extends AbstractController
{
    #[Route('/{id<\\d+>}', name: 'app_verify_email', methods: ['GET'])]
    public function verify(int $id, Request $request, EmailVerification $verification, EntityManagerInterface $entityManager, Security $security): Response
    {
        if ($security->isGranted('IS_AUTHENTICATED_2FA_IN_PROGRESS')) {
            return $this->redirectToRoute('2fa_login');
        }

        $signedInUser = $security->getUser();
        if ($signedInUser instanceof User && $signedInUser->id !== $id) {
            throw $this->createAccessDeniedException('This verification link belongs to another account. Sign out before opening it.');
        }

        $user = $entityManager->find(User::class, $id);
        if ($user === null || $user->emailVerified || !$verification->isLinkValid($request, $user)) {
            return $this->invalidLink();
        }

        // Only one request can transition this email address to verified.
        $updated = $entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.emailVerified', 'true')
            ->set('u.updatedAt', ':now')
            ->where('u.id = :id AND u.email = :email AND u.emailVerified = false AND u.deletedAt IS NULL')
            ->andWhere('(u.emailVerificationNonce = :nonce OR (u.emailVerificationNonce IS NULL AND :nonce IS NULL))')
            ->setParameter('id', $id)
            ->setParameter('email', $user->email)
            ->setParameter('nonce', $user->emailVerificationNonce)
            ->setParameter('now', new \DateTime())
            ->getQuery()
            ->execute();

        if ($updated !== 1) {
            return $this->invalidLink();
        }

        $entityManager->refresh($user);

        if ($signedInUser instanceof User && $security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute('app_account', status: Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'Email verified. You can now sign in.');

        return $this->redirectToRoute('app_login', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/resend', name: 'app_resend_verification', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsCsrfTokenValid('resend_verification', tokenKey: '_csrf_token')]
    public function resend(#[CurrentUser] User $user, EmailVerification $verification): Response
    {
        if (!$user->emailVerified) {
            try {
                $sent = $verification->send($user);
                $this->addFlash('account_email', $sent ? 'Verification link sent. Check your email.' : 'Please wait a minute before requesting another verification link.');
            } catch (TransportExceptionInterface) {
                $this->addFlash('account_email_error', 'The verification email could not be sent. Try again later.');
            }
        }

        return $this->redirectToRoute('app_account_edit', status: Response::HTTP_SEE_OTHER);
    }

    private function invalidLink(): Response
    {
        return new Response('This verification link is invalid, has expired, or has already been used.', Response::HTTP_BAD_REQUEST);
    }
}
