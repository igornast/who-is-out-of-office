<?php

declare(strict_types=1);

namespace App\Module\User\Controller;

use App\Module\User\DTO\PasswordResetRequestDTO;
use App\Module\User\Form\PasswordResetRequestType;
use App\Shared\Enum\PasswordResetNoticeEnum;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/password-reset/request', name: 'app_password_reset_request', methods: ['GET', 'POST'])]
class PasswordResetRequestController extends AbstractController
{
    public function __construct(
        private readonly UserFacadeInterface $userFacade,
        private readonly EmailFacadeInterface $emailFacade,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        #[Target('password_reset_request_email')]
        private readonly RateLimiterFactoryInterface $emailLimiter,
        #[Target('password_reset_request_ip')]
        private readonly RateLimiterFactoryInterface $ipLimiter,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $dto = new PasswordResetRequestDTO();
        $form = $this->createForm(PasswordResetRequestType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $token = $this->isWithinLimits($request, $dto->email) ? $this->userFacade->createPasswordResetToken($dto->email) : null;

            if (null !== $token) {
                try {
                    $this->emailFacade->sendPasswordResetEmail($dto->email, $token);
                } catch (MessengerExceptionInterface $e) {
                    $this->logger->error(sprintf('Failed to send password reset email: %s', $e->getMessage()));
                }
            }

            $this->addFlash('success', $this->translator->trans('password_reset.request.success'));

            return $this->redirectToRoute('app_password_reset_request');
        }

        $notice = $request->query->all()[PasswordResetNoticeEnum::QUERY_PARAMETER] ?? null;

        return $this->render('@AppUser/password_reset_request.html.twig', [
            'form' => $form->createView(),
            'notice' => is_string($notice) ? PasswordResetNoticeEnum::tryFrom($notice) : null,
        ]);
    }

    private function isWithinLimits(Request $request, string $email): bool
    {
        return $this->ipLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()
            && $this->emailLimiter->create(strtolower($email))->consume()->isAccepted();
    }
}
