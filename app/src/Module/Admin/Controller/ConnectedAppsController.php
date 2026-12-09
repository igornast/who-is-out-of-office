<?php

declare(strict_types=1);

namespace App\Module\Admin\Controller;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\RevokeConnectedAppDTO;
use App\Module\Admin\Form\RevokeConnectedAppFormType;
use App\Shared\Exception\OAuthGrantNotFoundException;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\OAuthFacadeInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class ConnectedAppsController extends AbstractController
{
    public const string MCP_SERVER_NAME = 'whoisooo';

    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly AppSettingsFacadeInterface $appSettingsFacade,
    ) {
    }

    #[Route('/app/settings/connected-apps', name: 'app_settings_connected_apps', methods: ['GET'])]
    public function index(): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $grants = $this->oauthFacade->getGrantsForUser($user->id->toString());
        $revokeForms = [];

        foreach ($grants as $grant) {
            $revokeForms[$grant->id] = $this->createForm(
                RevokeConnectedAppFormType::class,
                new RevokeConnectedAppDTO($grant->id),
            )->createView();
        }

        try {
            $metadata = $this->oauthFacade->getServerMetadata();
        } catch (OAuthServerMisconfiguredException) {
            $metadata = null;
        }

        $mcpEnabled = $this->appSettingsFacade->isMcpEnabled();
        $connectCommands = null !== $metadata && $mcpEnabled
            ? [
                'claude_code' => sprintf('claude mcp add --transport http %s %s', self::MCP_SERVER_NAME, $metadata->resource),
                'codex' => sprintf('codex mcp add %s --url %s', self::MCP_SERVER_NAME, $metadata->resource),
            ]
            : null;

        return $this->render('@AppAdmin/settings/connected_apps.html.twig', [
            'grants' => $grants,
            'revoke_forms' => $revokeForms,
            'metadata' => $metadata,
            'mcp_enabled' => $mcpEnabled,
            'connect_commands' => $connectCommands,
        ]);
    }

    #[Route('/app/settings/connected-apps/revoke', name: 'app_settings_connected_apps_revoke', methods: ['POST'])]
    public function revoke(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $dto = new RevokeConnectedAppDTO();
        $form = $this->createForm(RevokeConnectedAppFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && !$form->isValid()) {
            throw $this->createAccessDeniedException();
        }

        if ($form->isSubmitted()) {
            try {
                $this->oauthFacade->revokeGrant($dto->grantId, $user->id->toString());
                $this->addFlash('success', 'settings.connected_apps.success.revoked');
            } catch (OAuthGrantNotFoundException) {
                $this->addFlash('danger', 'settings.connected_apps.error.not_found');
            }
        }

        return $this->redirectToRoute('app_settings_connected_apps');
    }
}
