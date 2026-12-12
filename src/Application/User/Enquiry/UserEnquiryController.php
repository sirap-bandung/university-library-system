<?php

declare(strict_types=1);

namespace App\Application\User\Enquiry;

use App\Application\Enquiry\Command\ReplyToEnquiryCommand;
use App\Application\Enquiry\Command\SubmitEnquiryCommand;
use App\Entity\Enquiry;
use App\Entity\EnquiryReply;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/enquiry')]
final class UserEnquiryController extends AbstractController
{
    #[Route('/history', name: 'app_user_enquiries', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        EntityManagerInterface $entityManager,
        EnquiryImageStorage $imageStorage,
        ValidatorInterface $validator,
        MessageBusInterface $commandBus,
    ): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('GET') && $request->query->has('enquiry_image')) {
            $enquiry = $entityManager->getRepository(Enquiry::class)->find($request->query->getInt('enquiry_image'));
            if (!$enquiry instanceof Enquiry || !$this->canViewEnquiry($user, $enquiry)) {
                throw $this->createNotFoundException('Image not found.');
            }

            return $this->imageResponse($enquiry->imageFilename, $imageStorage);
        }

        if ($request->isMethod('GET') && $request->query->has('reply_image')) {
            $reply = $entityManager->getRepository(EnquiryReply::class)->find($request->query->getInt('reply_image'));
            if (!$reply instanceof EnquiryReply || !$this->canViewEnquiry($user, $reply->enquiry)) {
                throw $this->createNotFoundException('Image not found.');
            }

            return $this->imageResponse($reply->imageFilename, $imageStorage);
        }

        if ($request->isMethod('POST') && $request->request->get('action') === 'reply') {
            return $this->replyToEnquiry($request, $entityManager, $user, $imageStorage, $validator, $commandBus);
        }

        $enquiry = new Enquiry();
        $form = $this->createForm(UserEnquiryFormType::class, $enquiry);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $enquiry->user = $user;
            $image = $form->get('image')->getData();
            $imageFilename = null;
            if ($image instanceof UploadedFile) {
                $imageFilename = $imageStorage->store($image);
            }
            $commandBus->dispatch(new SubmitEnquiryCommand($enquiry, $user, $imageFilename));

            $this->addFlash('success', 'Your enquiry has been submitted.');

            return $this->redirectToRoute('app_user_enquiries', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('user/enquiry.html.twig', [
            'form' => $form,
            'enquiries' => $entityManager->getRepository(Enquiry::class)->findBy(
                ['user' => $user],
                ['submittedAt' => 'DESC'],
            ),
        ]);
    }

    #[Route('/{id}', name: 'app_user_enquiry_show', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function show(int $id, EntityManagerInterface $entityManager): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $enquiry = $entityManager->getRepository(Enquiry::class)->find($id);
        if (!$enquiry instanceof Enquiry || $enquiry->user->id !== $user->id) {
            throw $this->createNotFoundException('Enquiry not found.');
        }

        return $this->render('user/enquiry_show.html.twig', [
            'enquiry' => $enquiry,
        ]);
    }

    private function replyToEnquiry(
        Request $request,
        EntityManagerInterface $entityManager,
        User $user,
        EnquiryImageStorage $imageStorage,
        ValidatorInterface $validator,
        MessageBusInterface $commandBus,
    ): Response
    {
        $id = $request->request->getInt('enquiry_id');
        $enquiry = $entityManager->getRepository(Enquiry::class)->find($id);
        if (!$enquiry instanceof Enquiry || $enquiry->user->id !== $user->id) {
            throw $this->createNotFoundException('Enquiry not found.');
        }

        if (!$this->isCsrfTokenValid('user_enquiry_reply_' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid reply form submission.');
        }

        $content = trim((string) $request->request->get('content', ''));
        if ($content === '' || strlen($content) > 10000) {
            $this->addFlash('warning', 'Enter a reply of up to 10,000 characters.');

            return $this->redirectToRoute('app_user_enquiry_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $image = $request->files->get('image');
        $imageFilename = null;
        if ($image !== null) {
            if (!$image instanceof UploadedFile || !$image->isValid()) {
                $this->addFlash('warning', 'The image could not be uploaded. Choose a valid image under 20 MB.');

                return $this->redirectToRoute('app_user_enquiry_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            }

            $violations = $validator->validate($image, new Assert\Image(
                maxSize: '20M',
                mimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/avif'],
            ));
            if (count($violations) > 0) {
                foreach ($violations as $violation) {
                    $this->addFlash('warning', $violation->getMessage());
                }

                return $this->redirectToRoute('app_user_enquiry_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            }

            $imageFilename = $imageStorage->store($image);
        }

        $commandBus->dispatch(new ReplyToEnquiryCommand($enquiry, $user, $content, $imageFilename, reopen: true));

        $this->addFlash('success', 'Your reply has been sent. Staff will review it.');

        return $this->redirectToRoute('app_user_enquiry_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    private function canViewEnquiry(User $user, Enquiry $enquiry): bool
    {
        return $enquiry->user->id === $user->id
            || $this->isGranted('ROLE_STAFF')
            || $this->isGranted('ROLE_ADMIN');
    }

    private function imageResponse(?string $filename, EnquiryImageStorage $imageStorage): Response
    {
        if ($filename === null) {
            throw $this->createNotFoundException('Image not found.');
        }

        $path = $imageStorage->path($filename);
        if (!is_file($path)) {
            throw $this->createNotFoundException('Image not found.');
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', mime_content_type($path) ?: 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, basename($path));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
