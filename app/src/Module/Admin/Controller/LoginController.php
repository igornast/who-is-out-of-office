<?php

declare(strict_types=1);

namespace App\Module\Admin\Controller;

use App\Infrastructure\Security\OAuthAuthorizeTargetPathValidator;
use App\Shared\Enum\LoginNoticeEnum;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Contracts\Translation\TranslatorInterface;

class LoginController extends AbstractController
{
    public function __construct(
        private readonly OAuthAuthorizeTargetPathValidator $targetPathValidator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/login', name: 'app_login')]
    public function index(AuthenticationUtils $authenticationUtils, Request $request): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        $targetPath = $request->getSession()->get('_security.main.target_path');
        $targetPath = is_string($targetPath) && $this->targetPathValidator->isSafe($request, $targetPath) ? $targetPath : $this->generateUrl('app_dashboard');
        $notice = $request->query->all()[LoginNoticeEnum::QUERY_PARAMETER] ?? null;

        return $this->render('@AppAdmin/page/login.html.twig', [
            'error' => $error,
            'last_username' => $lastUsername,
            'page_title' => $this->translator->trans('login.page_title'),
            'csrf_token_intention' => 'authenticate',
            'target_path' => $targetPath,
            'notice' => is_string($notice) ? LoginNoticeEnum::tryFrom($notice) : null,
        ]);
    }
}
