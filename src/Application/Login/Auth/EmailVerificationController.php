<?php

declare(strict_types=1);

namespace App\Application\Login\Auth;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[Route('/verify-email')]
final class EmailVerificationController extends AbstractController
{
    public const string REGISTRATION_SESSION_USER = 'registration.pending_user_id';

    #[Route('', name: 'app_verification_pending', methods: ['GET'])]
    public function index(Request $request, Security $security, EntityManagerInterface $entityManager): Response
    {
        $user = $security->getUser();
        if ($user instanceof User && $user->emailVerified && $security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute('app_account');
        }

        $message = null;
        if ($request->query->getBoolean('check')) {
            $pendingId = $request->getSession()->get(self::REGISTRATION_SESSION_USER);
            $pendingUser = $user instanceof User ? $user : (\is_int($pendingId) ? $entityManager->find(User::class, $pendingId) : null);

            $message = match (true) {
                $pendingUser !== null && !$pendingUser->emailVerified =>
                    'Your email is still unverified. Open the link in your verification email and check again.',
                $pendingUser !== null =>
                    'Your email is verified. Use the sign-in link below to continue.',
                default =>
                    'If you verified your email in another browser, use the sign-in link below.',
            };
        }

        return $this->render('login/verify_email_pending.html.twig', [
            'verificationStatus' => $message,
        ], new Response(headers: ['Cache-Control' => 'no-store']));
    }

    #[Route('/{id<\\d+>}', name: 'app_verify_email', methods: ['GET'])]
    public function verify(int $id, Request $request, UriSigner $signer, EntityManagerInterface $entityManager, Security $security): Response
    {
        if (!$signer->checkRequest($request)) {
            return $this->invalidLink();
        }

        $user = $entityManager->find(User::class, $id);
        if ($user === null || $user->emailVerified || !hash_equals(EmailVerification::addressDigest($user), $request->query->getString('email'))) {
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

        $session = $request->getSession();
        if ($session->get(self::REGISTRATION_SESSION_USER) === $id) {
            $session->remove(self::REGISTRATION_SESSION_USER);

            if ($security->getToken() === null) {
                $security->login($user, 'form_login', attributes: [RegistrationTwoFactorCondition::VERIFIED_REGISTRATION => true]);

                return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
            }
        }

        $signedInUser = $security->getUser();
        if ($signedInUser instanceof User && $signedInUser->id === $id && $security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute('app_account', status: Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'Email verified. You can now sign in.');

        return $this->redirectToRoute('app_login', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/resend', name: 'app_resend_verification', methods: ['POST'])]
    #[IsCsrfTokenValid('resend_verification', tokenKey: '_csrf_token')]
    public function resend(Request $request, EntityManagerInterface $entityManager, EmailVerification $verification, Security $security): Response
    {
        $user = $security->getUser();
        if (!$user instanceof User || !$security->isGranted('IS_AUTHENTICATED_FULLY')) {
            $email = trim($request->request->getString('email'));
            $user = $email === '' || strlen($email) > 254
                ? null
                : $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        }

        if ($user !== null && !$user->emailVerified) {
            try {
                $verification->send($user);
            } catch (TransportExceptionInterface) {
                // Keep the same response for every address.
            }
        }

        $this->addFlash('verification', 'If the address needs verification, a link will be sent. Please wait a minute between requests.');

        return $this->redirectToRoute('app_verification_pending', status: Response::HTTP_SEE_OTHER);
    }

    private function invalidLink(): Response
    {
        return new Response('This verification link is invalid, has expired, or has already been used.', Response::HTTP_BAD_REQUEST);
    }
}
