<?php

declare(strict_types=1);

namespace App\Module\OAuth\Controller;

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\OAuthCorsResponder;
use App\Module\OAuth\Service\OAuthRequestParameters;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\RefreshAccessTokenCommand;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

class OAuthTokenController extends AbstractController
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly OAuthCorsResponder $corsResponder,
        private readonly OAuthRequestParameters $parameters,
        private readonly LoggerInterface $logger,
        #[Target('oauth_token')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/oauth/token', name: 'oauth_token', methods: ['POST', 'OPTIONS'])]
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
            $response = $this->error('slow_down', 'Too many token requests.', Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }
        $params = $request->request->all();
        try {
            $grantType = $this->required($params, 'grant_type');
            $clientId = $this->required($params, 'client_id');
            if ('authorization_code' === $grantType) {
                $pair = $this->oauthFacade->exchangeAuthorizationCode(new ExchangeAuthorizationCodeCommand(
                    code: $this->required($params, 'code'),
                    clientId: $clientId,
                    redirectUri: $this->required($params, 'redirect_uri'),
                    codeVerifier: $this->required($params, 'code_verifier'),
                    resource: $this->optional($params, 'resource'),
                ));
            } elseif ('refresh_token' === $grantType) {
                $pair = $this->oauthFacade->refreshAccessToken(new RefreshAccessTokenCommand(
                    refreshToken: $this->required($params, 'refresh_token'),
                    clientId: $clientId,
                    scope: $this->optional($params, 'scope'),
                    resource: $this->optional($params, 'resource'),
                ));
            } else {
                throw new OAuthErrorException('unsupported_grant_type', 'Unsupported grant type.');
            }
            $body = $pair->toResponseArray();
            $body['iss'] = $this->oauthFacade->getServerMetadata()->issuer;

            return $this->corsResponder->addHeaders(new JsonResponse($body));
        } catch (OAuthErrorException $exception) {
            return $this->error($exception->error, $exception->description, $exception->httpStatus);
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]', ['exception' => $exception->getMessage()]);

            return $this->error('server_error', 'OAuth server is unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (UniqueConstraintViolationException|DeadlockException) {
            return $this->error('invalid_grant', 'Invalid authorization grant.');
        }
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

    /** @param array<string, mixed> $params */
    private function optional(array $params, string $name): ?string
    {
        if (!array_key_exists($name, $params)) {
            return null;
        }
        $value = $this->parameters->string($params, $name);
        if (null === $value) {
            throw new OAuthErrorException('invalid_request', sprintf('Invalid parameter: %s.', $name));
        }

        return '' === $value ? null : $value;
    }

    private function error(string $error, string $description, int $status = Response::HTTP_BAD_REQUEST): Response
    {
        return $this->corsResponder->addHeaders(new JsonResponse(['error' => $error, 'error_description' => $description], $status));
    }
}
