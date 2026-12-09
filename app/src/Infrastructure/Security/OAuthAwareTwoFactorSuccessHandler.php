<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

class OAuthAwareTwoFactorSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    use TargetPathTrait;

    public function __construct(private readonly OAuthAuthorizeTargetPathValidator $targetPathValidator)
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        $session = $request->getSession();
        $target = $this->getTargetPath($session, 'main');
        $this->removeTargetPath($session, 'main');

        if (null !== $target && $this->targetPathValidator->isSafe($request, $target)) {
            return new RedirectResponse($target);
        }

        return new RedirectResponse('/app/dashboard');
    }
}
