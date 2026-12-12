<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Twig\Environment;

final readonly class ManageUsersAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    private const string MESSAGE = 'You don’t have permission to access this part of Manage Users.';

    public function __construct(private Environment $twig)
    {
    }

    #[\Override]
    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        $path = $request->getPathInfo();
        if ($path !== '/admin/users' && !str_starts_with($path, '/admin/users/')) {
            return null;
        }

        $headers = ['Cache-Control' => 'no-store'];
        if ($request->isXmlHttpRequest()) {
            return new JsonResponse(['error' => self::MESSAGE], Response::HTTP_FORBIDDEN, $headers);
        }

        return new Response(
            $this->twig->render('@User/manage_users_denied.html.twig', ['message' => self::MESSAGE]),
            Response::HTTP_FORBIDDEN,
            $headers,
        );
    }
}
