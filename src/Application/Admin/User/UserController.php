<?php

declare(strict_types=1);

namespace App\Application\Admin\User;

use App\Application\Login\Register\UserRegistrationDto;
use App\Application\User\Account\EditAccount\AccountDetailsDto;
use App\Entity\User;
use App\Security\Voter\UserManagementVoter;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\NotBlank;

#[Route('/admin/users')]
final class UserController extends AbstractController
{
    #[Route('', name: 'app_admin_users')]
    #[IsGranted(UserManagementVoter::USER_LIST)]
    public function index(
        Request $request,
        DataTableFactory $dataTableFactory,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] UserTableFilters $filters = new UserTableFilters(),
    ): Response {
        $table = $dataTableFactory->createFromType(UserTableType::class, ['filters' => $filters])
            ->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('admin/users.html.twig', [
            'datatable' => $table,
            'filters' => $filters,
            'roleChoices' => $this->roleChoices(),
        ]);
    }

    #[Route('/{id<\d+>}', name: 'app_admin_user_view', methods: ['GET'])]
    #[IsGranted(UserManagementVoter::USER_VIEW, subject: 'user')]
    public function view(User $user): Response
    {
        return $this->render('admin/user.html.twig', ['user' => $user]);
    }

    #[Route('/new', name: 'app_admin_user_create', methods: ['GET', 'POST'])]
    #[IsGranted(UserManagementVoter::USER_CREATE)]
    public function create(Request $request, UserAdministrationInterface $administration): Response
    {
        $details = new UserRegistrationDto();
        $form = $this->createForm(UserRegistrationDto::class, $details, ['csrf_token_id' => 'admin_user_create'])
            ->add('role', ChoiceType::class, [
                'mapped' => false,
                'choices' => $this->roleChoices(),
                'constraints' => [new NotBlank()],
            ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $result = $administration->create($details, $form->get('role')->getData());
                if ($result instanceof User) {
                    $this->addFlash('user_management', 'Account created.');

                    return $this->redirectToRoute('app_admin_user_view', ['id' => $result->id], Response::HTTP_SEE_OTHER);
                }

                foreach ($result as $field => $message) {
                    $form->get($field)->addError(new FormError($message));
                }
            } catch (UniqueConstraintViolationException) {
                $form->addError(new FormError('This username or email address is already in use.'));
            }
        }

        return $this->render('admin/user_form.html.twig', ['form' => $form, 'title' => 'Create account']);
    }

    #[Route('/{id<\d+>}/edit', name: 'app_admin_user_edit', methods: ['GET', 'POST'])]
    #[IsGranted(UserManagementVoter::USER_EDIT, subject: 'user')]
    public function edit(User $user, Request $request, UserAdministrationInterface $administration): Response
    {
        $details = new AccountDetailsDto();
        $details->username = $user->username;
        $form = $this->createForm(AccountDetailsDto::class, $details, ['csrf_token_id' => 'admin_user_edit_'.$user->id]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($administration->updateUsername($user, $details->username)) {
                $this->addFlash('user_management', 'Username updated.');

                return $this->redirectToRoute('app_admin_user_view', ['id' => $user->id], Response::HTTP_SEE_OTHER);
            }

            $form->get('username')->addError(new FormError('This username is already in use.'));
        }

        return $this->render('admin/user_form.html.twig', ['form' => $form, 'title' => 'Edit username', 'user' => $user]);
    }

    #[Route('/{id<\d+>}/role', name: 'app_admin_user_role', methods: ['GET', 'POST'])]
    #[IsGranted(UserManagementVoter::USER_CHANGE_ROLE, subject: 'user')]
    public function changeRole(User $user, Request $request, UserAdministrationInterface $administration): Response
    {
        $choices = $this->roleChoices();
        $roles = array_values(array_intersect($user->roles, $choices));
        $currentRole = count($roles) === 1 ? $roles[0] : null;
        $form = $this->createFormBuilder(['role' => $currentRole], ['csrf_token_id' => 'admin_user_role_'.$user->id])
            ->add('role', ChoiceType::class, ['choices' => $choices, 'placeholder' => 'Choose a role'])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $role = $form->get('role')->getData();
            if (is_string($role)) {
                $administration->changeRole($user, $role);
                $this->addFlash('user_management', 'Role updated.');

                return $this->redirectToRoute('app_admin_user_view', ['id' => $user->id], Response::HTTP_SEE_OTHER);
            }

            $form->get('role')->addError(new FormError('Choose a role.'));
        }

        return $this->render('admin/user_form.html.twig', ['form' => $form, 'title' => 'Change role', 'user' => $user]);
    }

    #[Route('/{id<\d+>}/block', name: 'app_admin_user_block', methods: ['POST'])]
    #[IsGranted(UserManagementVoter::USER_BLOCK, subject: 'user')]
    public function block(User $user, Request $request, UserAdministrationInterface $administration): Response
    {
        if (!$this->isCsrfTokenValid('block_user_'.$user->id, $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException();
        }

        $administration->block($user);
        $this->addFlash('user_management', 'Account blocked. Its history was retained.');

        return $this->redirectToRoute('app_admin_user_view', ['id' => $user->id], Response::HTTP_SEE_OTHER);
    }

    /** @return array<string, string> */
    private function roleChoices(): array
    {
        return UserManagementVoter::assignableRoleChoices($this->isGranted(UserManagementVoter::USER_ADMIN));
    }
}
