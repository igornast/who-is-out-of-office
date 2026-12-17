<?php

declare(strict_types=1);

namespace App\Module\User\Controller;

use App\Module\User\DTO\UserInvitationRequestDTO;
use App\Module\User\Form\UserInvitationType;
use App\Module\User\Repository\InvitationRepositoryInterface;
use App\Shared\DTO\InvitationDTO;
use App\Shared\Enum\LoginNoticeEnum;
use App\Shared\Facade\UserFacadeInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/invitation/{token}', name: 'app_user_invitation', methods: ['GET', 'POST'])]
class InvitationController extends AbstractController
{
    public function __construct(
        #[Autowire(param: 'slack.enabled')]
        private readonly bool $slackEnabled,
        private readonly InvitationRepositoryInterface $invitationRepository,
        private readonly UserFacadeInterface $userFacade,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(string $token, Request $request): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        $invitationDTO = $this->invitationRepository->findOneByToken($token);

        if (!$invitationDTO instanceof InvitationDTO) {
            return $this->redirectToRoute('app_login', [
                LoginNoticeEnum::QUERY_PARAMETER => LoginNoticeEnum::InvalidInvitation->value,
            ]);
        }

        $form = $this->createForm(UserInvitationType::class, new UserInvitationRequestDTO('', '', ''), [
            'slack_enabled' => $this->slackEnabled,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UserInvitationRequestDTO $invitationRequestDTO */
            $invitationRequestDTO = $form->getData();

            $this->userFacade->acceptUserInvitation($invitationRequestDTO, $invitationDTO);

            $this->addFlash('success', $this->translator->trans('invitation.flash.activated'));

            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('@AppUser/invitation_accept.html.twig', [
            'form' => $form->createView(),
        ]);
    }
}
