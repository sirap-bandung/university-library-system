<?php

declare(strict_types=1);

namespace App\Application\User\Account;

use App\Entity\CardRenewal;
use App\Entity\LibraryCard;
use App\Entity\User;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AccountController extends AbstractController
{
    #[Route('/profile', name: 'app_profile')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function profile(#[CurrentUser] User $user): Response
    {
        return $this->render('user/profile.html.twig', [
            'user' => $user
        ]);
    }

    #[Route('/profile/library-card/register', name: 'app_profile_library_card_register', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function registerLibraryCard(
        Request $request,
        #[CurrentUser] User $user,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('library_card_register', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if ($user->libraryCard !== null) {
            return $this->redirectToRoute('app_profile');
        }

        $cardHolderName = trim($request->request->getString('cardHolderName'));
        if ($cardHolderName === '') {
            $this->addFlash('error', 'Enter your full name to register for a library card.');

            return $this->redirectToRoute('app_profile');
        }

        $libraryCard = new LibraryCard();
        $libraryCard->user = $user;
        $libraryCard->cardHolderName = $cardHolderName;

        $initialRenewal = new CardRenewal();
        $initialRenewal->libraryCard = $libraryCard;
        $initialRenewal->expiresAt = (new DateTimeImmutable())->modify('+1 year');
        $libraryCard->renewals->add($initialRenewal);

        $user->libraryCard = $libraryCard;
        $entityManager->persist($libraryCard);
        $entityManager->flush();

        $this->addFlash('success', 'Your library card has been registered.');

        return $this->redirectToRoute('app_profile');
    }

    #[Route('/profile/library-card/renew', name: 'app_profile_library_card_renew', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function renewLibraryCard(
        Request $request,
        #[CurrentUser] User $user,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('library_card_renew', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $libraryCard = $user->libraryCard;
        if ($libraryCard === null) {
            return $this->redirectToRoute('app_profile');
        }

        $now = new DateTimeImmutable();
        $latestRenewal = $libraryCard->renewals->last();

        if ($latestRenewal !== false && $latestRenewal->expiresAt > $now) {
            $this->addFlash('error', 'Your library card has not expired yet.');

            return $this->redirectToRoute('app_profile');
        }

        $renewal = new CardRenewal();
        $renewal->libraryCard = $libraryCard;
        $renewal->expiresAt = $now->modify('+1 year');

        $libraryCard->renewals->add($renewal);
        $entityManager->persist($renewal);
        $entityManager->flush();

        $this->addFlash('success', 'Your library card has been renewed.');

        return $this->redirectToRoute('app_profile');
    }
}
