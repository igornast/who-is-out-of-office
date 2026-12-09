<?php

declare(strict_types=1);

namespace App\Module\Mcp\Controller;

use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ProtectedResourceMetadataController extends AbstractController
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/.well-known/oauth-protected-resource/mcp', name: 'mcp_protected_resource_metadata', methods: ['GET', 'OPTIONS'])]
    #[Route('/.well-known/oauth-protected-resource', name: 'mcp_protected_resource_metadata_root', methods: ['GET', 'OPTIONS'])]
    public function __invoke(Request $request): Response
    {
        if (Request::METHOD_OPTIONS === $request->getMethod()) {
            return $this->cors(new Response('', Response::HTTP_NO_CONTENT));
        }

        try {
            $metadata = $this->oauthFacade->getServerMetadata();
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]: Protected resource metadata unavailable, OAuth server misconfigured.', ['exception' => $exception->getMessage()]);

            return $this->cors(new JsonResponse([
                'error' => 'server_error',
                'error_description' => 'OAuth server is unavailable.',
            ], Response::HTTP_SERVICE_UNAVAILABLE));
        }

        return $this->cors(new JsonResponse([
            'resource' => $metadata->resource,
            'authorization_servers' => [$metadata->issuer],
            'scopes_supported' => $metadata->supportedScopes,
            'bearer_methods_supported' => ['header'],
            'resource_name' => "Who's OOO",
        ]));
    }

    private function cors(Response $response): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept');

        return $response;
    }
}
