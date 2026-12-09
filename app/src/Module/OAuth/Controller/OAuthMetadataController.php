<?php

declare(strict_types=1);

namespace App\Module\OAuth\Controller;

use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Module\OAuth\Service\OAuthCorsResponder;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class OAuthMetadataController extends AbstractController
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly OAuthCorsResponder $corsResponder,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/.well-known/oauth-authorization-server', name: 'oauth_metadata', methods: ['GET', 'OPTIONS'])]
    public function __invoke(Request $request): Response
    {
        if (Request::METHOD_OPTIONS === $request->getMethod()) {
            return $this->corsResponder->preflight();
        }

        try {
            $metadata = $this->oauthFacade->getServerMetadata();
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]', ['exception' => $exception->getMessage()]);

            return $this->corsResponder->addHeaders(new JsonResponse([
                'error' => 'server_error',
                'error_description' => 'OAuth server is unavailable.',
            ], Response::HTTP_SERVICE_UNAVAILABLE));
        }

        $response = new JsonResponse([
            'issuer' => $metadata->issuer,
            'authorization_endpoint' => $metadata->authorizationEndpoint,
            'token_endpoint' => $metadata->tokenEndpoint,
            'revocation_endpoint' => $metadata->revocationEndpoint,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => $metadata->supportedScopes,
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => true,
        ]);
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $this->corsResponder->addHeaders($response, false);
    }
}
