<?php

declare(strict_types=1);

namespace App\Module\Admin\Controller;

use App\Infrastructure\Security\OAuthAuthorizeTargetPathValidator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class LoginController extends AbstractController
{
    public function __construct(private readonly OAuthAuthorizeTargetPathValidator $targetPathValidator)
    {
    }

    #[Route('/login', name: 'app_login')]
    public function index(AuthenticationUtils $authenticationUtils, Request $request): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        $targetPath = $request->getSession()->get('_security.main.target_path');
        $targetPath = is_string($targetPath) && $this->targetPathValidator->isSafe($request, $targetPath) ? $targetPath : $this->generateUrl('app_dashboard');

        return $this->render('@AppAdmin/page/login.html.twig', [
            'error' => $error,
            'last_username' => $lastUsername,
            'page_title' => 'Who\'s OOO | Sign In',
            'csrf_token_intention' => 'authenticate',
            'target_path' => $targetPath,
        ]);
    }
}
