<?php

declare(strict_types=1);

namespace App\Module\OAuth\Controller;

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\OAuthCorsResponder;
use App\Module\OAuth\Service\OAuthRequestParameters;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

class OAuthRevocationController extends AbstractController
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly OAuthCorsResponder $corsResponder,
        private readonly OAuthRequestParameters $parameters,
        private readonly LoggerInterface $logger,
        #[Target('oauth_revoke')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/oauth/revoke', name: 'oauth_revoke', methods: ['POST', 'OPTIONS'])]
    public function __invoke(Request $request): Response
    {
        if (Request::METHOD_OPTIONS === $request->getMethod()) {
            return $this->corsResponder->preflight();
        }
        try {
            $this->oauthFacade->assertServerUsable();
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]', ['exception' => $exception->getMessage()]);

            return $this->error('server_error', 'OAuth server is unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $limit = $this->limiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            $response = $this->error('slow_down', 'Too many revocation requests.', Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }
        $params = $request->request->all();
        try {
            $token = $this->required($params, 'token');
            $clientId = $this->required($params, 'client_id');
            $this->oauthFacade->revokeToken($token, $clientId);
        } catch (OAuthErrorException $exception) {
            return $this->error($exception->error, $exception->description, $exception->httpStatus);
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]', ['exception' => $exception->getMessage()]);

            return $this->error('server_error', 'OAuth server is unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->corsResponder->addHeaders(new JsonResponse(null, Response::HTTP_OK));
    }

    /** @param array<string, mixed> $params */
    private function required(array $params, string $name): string
    {
        $value = $this->parameters->string($params, $name);
        if (null === $value || '' === $value) {
            throw new OAuthErrorException('invalid_request', sprintf('Missing parameter: %s.', $name));
        }

        return $value;
    }

    private function error(string $error, string $description, int $status = Response::HTTP_BAD_REQUEST): Response
    {
        return $this->corsResponder->addHeaders(new JsonResponse(['error' => $error, 'error_description' => $description], $status));
    }
}
