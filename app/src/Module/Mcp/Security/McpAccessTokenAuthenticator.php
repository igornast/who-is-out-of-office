<?php

declare(strict_types=1);

namespace App\Module\Mcp\Security;

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Service\McpCorsHeaders;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

class McpAccessTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return 1 === preg_match('/^Bearer\s+\S+$/i', (string) $request->headers->get('Authorization'));
    }

    public function authenticate(Request $request): Passport
    {
        $authorization = (string) $request->headers->get('Authorization');
        preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches);
        $rawToken = $matches[1] ?? '';
        $token = $this->oauthFacade->validateAccessToken($rawToken);
        if (!$token instanceof OAuthAccessTokenDTO) {
            throw new AuthenticationException('Invalid access token.');
        }

        $principal = new McpPrincipalDTO($token->userId, $token->clientId, $token->grantId, $token->scopes, []);
        $passport = new SelfValidatingPassport(new UserBadge($token->userEmail));
        $passport->setAttribute('mcp_principal', $principal);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $token = new PostAuthenticationToken($user, $firewallName, $user->getRoles());
        $principal = $passport->getAttribute('mcp_principal');
        if (!$principal instanceof McpPrincipalDTO) {
            throw new \LogicException('MCP principal is not available.');
        }
        $token->setAttribute('mcp_principal', new McpPrincipalDTO($principal->userId, $principal->clientId, $principal->grantId, $principal->scopes, $user->getRoles()));

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->challenge(false);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return $this->challenge(true);
    }

    private function challenge(bool $invalidToken): Response
    {
        try {
            $metadata = $this->oauthFacade->getServerMetadata();
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]: MCP endpoint unavailable, OAuth server misconfigured.', ['exception' => $exception->getMessage()]);
            $response = new JsonResponse([
                'error' => 'server_error',
                'error_description' => 'OAuth server is unavailable.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
            $response->headers->set('Access-Control-Expose-Headers', McpCorsHeaders::EXPOSE_HEADERS);
            $response->headers->set('Vary', 'Origin');

            return $response;
        }
        $value = sprintf('Bearer resource_metadata="%s", scope="%s"', $metadata->protectedResourceMetadataUrl, implode(' ', $metadata->defaultScopes));
        if ($invalidToken) {
            $value .= ', error="invalid_token"';
        }

        $response = new JsonResponse(['error' => 'invalid_token'], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('WWW-Authenticate', $value);
        $response->headers->set('Access-Control-Expose-Headers', McpCorsHeaders::EXPOSE_HEADERS);
        $response->headers->set('Vary', 'Origin');

        return $response;
    }
}
