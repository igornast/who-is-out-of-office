<?php

declare(strict_types=1);

namespace App\Module\Mcp\Controller;

use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpScopeGuard;
use App\Module\Mcp\Server\McpServerFactory;
use App\Module\Mcp\Service\McpCorsHeaders;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

class McpController extends AbstractController
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly McpPrincipalProvider $principalProvider,
        private readonly McpScopeGuard $scopeGuard,
        private readonly McpServerFactory $serverFactory,
        private readonly McpCorsHeaders $corsHeaders,
        private readonly LoggerInterface $logger,
        #[Target('mcp_request')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/mcp', name: 'mcp_endpoint', methods: ['POST', 'GET', 'DELETE', 'OPTIONS'])]
    public function __invoke(Request $request): Response
    {
        if (Request::METHOD_OPTIONS === $request->getMethod()) {
            return $this->preflight($request);
        }

        try {
            $this->oauthFacade->assertServerUsable();
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]: MCP endpoint unavailable, OAuth server misconfigured.', ['exception' => $exception->getMessage()]);
            $response = new Response('MCP server is unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);

            return $this->withExposeHeaders($response, $request);
        }

        $principal = $this->principalProvider->current();
        $limit = $this->limiter->create($principal->userId)->consume();
        if (!$limit->isAccepted()) {
            $response = new Response('', Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $this->withExposeHeaders($response, $request);
        }
        $scopeResponse = $this->scopeGuard->check($request, $principal);
        if (null !== $scopeResponse) {
            return $this->withExposeHeaders($scopeResponse, $request);
        }

        $psrFactory = new HttpFactory();
        $psrRequest = new PsrHttpFactory($psrFactory, $psrFactory, $psrFactory, $psrFactory)->createRequest($request);
        $psrRequest = $psrRequest
            ->withAttribute(AccessToken::class, new AccessToken(array_map(static fn ($scope): string => $scope->value, $principal->scopes), [
                'sub' => $principal->userId,
                'client_id' => $principal->clientId,
            ]))
            ->withAttribute(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $principal->userId);
        $metadata = $this->oauthFacade->getServerMetadata();
        $transport = new StreamableHttpTransport(
            $psrRequest,
            $psrFactory,
            $psrFactory,
            $this->logger,
            [
                new CorsMiddleware(),
                new DnsRebindingProtectionMiddleware([$metadata->host]),
            ],
            65536,
        );
        $psrResponse = $this->serverFactory->create()->run($transport);
        $response = new HttpFoundationFactory()->createResponse($psrResponse);

        return $this->withExposeHeaders($response, $request);
    }

    private function preflight(Request $request): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Access-Control-Allow-Methods', 'POST, GET, DELETE, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Session-Id, Mcp-Method, Mcp-Name, Last-Event-ID');
        $response->headers->set('Access-Control-Max-Age', '600');

        return $this->withExposeHeaders($this->corsHeaders->add($request, $response), $request);
    }

    private function withExposeHeaders(Response $response, Request $request): Response
    {
        $response->headers->set('Access-Control-Expose-Headers', McpCorsHeaders::EXPOSE_HEADERS);

        return $this->corsHeaders->add($request, $response);
    }
}
