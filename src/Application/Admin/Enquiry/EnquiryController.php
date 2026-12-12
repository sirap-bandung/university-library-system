<?php

declare(strict_types=1);

namespace App\Application\Admin\Enquiry;

use App\Application\Enquiry\Command\ChangeEnquiryStatusCommand;
use App\Application\Enquiry\Command\ReplyToEnquiryCommand;
use App\Entity\Enquiry;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/enquiries')]
final class EnquiryController extends AbstractController
{
    #[Route('', name: 'app_admin_enquiries', methods: ['GET'])]
    public function index(Request $request, DataTableFactory $dataTableFactory): Response
    {
        $table = $dataTableFactory->createFromType(EnquiryTableType::class)
            ->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('admin/enquiries.html.twig', ['datatable' => $table]);
    }

    #[Route('/{id}', name: 'app_admin_enquiry_show', requirements: ['id' => '\\d+'], methods: ['GET', 'POST'])]
    public function show(
        int $id,
        Request $request,
        EntityManagerInterface $entityManager,
        MessageBusInterface $commandBus,
    ): Response
    {
        $enquiry = $entityManager->getRepository(Enquiry::class)->find($id);
        if (!$enquiry instanceof Enquiry) {
            throw $this->createNotFoundException('Enquiry not found.');
        }

        if ($request->isMethod('POST')) {
            $action = (string) $request->request->get('action', '');
            $token = (string) $request->request->get('_token', '');

            if ($action === 'status' && $this->isCsrfTokenValid('enquiry_status_' . $id, $token)) {
                $status = (string) $request->request->get('status', '');
                try {
                    $commandBus->dispatch(new ChangeEnquiryStatusCommand($enquiry, $status));
                    $this->addFlash('success', 'Enquiry status updated.');
                } catch (InvalidArgumentException) {
                    $this->addFlash('warning', 'Choose a valid enquiry status.');
                }
            } elseif ($action === 'reply' && $this->isCsrfTokenValid('enquiry_reply_' . $id, $token)) {
                $content = trim((string) $request->request->get('content', ''));
                $author = $this->getUser();
                if ($content === '' || strlen($content) > 10000 || !$author instanceof User) {
                    $this->addFlash('warning', 'Enter a reply of up to 10,000 characters.');
                } else {
                    $commandBus->dispatch(new ReplyToEnquiryCommand($enquiry, $author, $content));
                    $this->addFlash('success', 'Reply sent.');
                }
            } else {
                throw $this->createAccessDeniedException('Invalid enquiry form submission.');
            }

            return $this->redirectToRoute('app_admin_enquiry_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/enquiry_show.html.twig', ['enquiry' => $enquiry]);
    }
}
