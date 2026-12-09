<?php

declare(strict_types=1);

namespace App\Module\Mcp\Security;

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Tool\McpToolInterface;
use App\Shared\Facade\OAuthFacadeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

class McpScopeGuard
{
    /** @param ServiceProviderInterface<object> $toolLocator */
    public function __construct(
        #[AutowireLocator('app.mcp_tool')]
        private readonly ServiceProviderInterface $toolLocator,
        private readonly OAuthFacadeInterface $oauthFacade,
    ) {
    }

    public function check(Request $request, McpPrincipalDTO $principal): ?Response
    {
        $content = $request->getContent();
        if (strlen($content) > 65536) {
            return null;
        }
        try {
            $payload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($payload) || 'tools/call' !== ($payload['method'] ?? null) || !is_array($payload['params'] ?? null)) {
            return null;
        }
        $name = $payload['params']['name'] ?? null;
        if (!is_string($name)) {
            return null;
        }
        foreach (array_keys($this->toolLocator->getProvidedServices()) as $serviceId) {
            $tool = $this->toolLocator->get($serviceId);
            if (!$tool instanceof McpToolInterface || $tool->name() !== $name || $principal->hasScope($tool->requiredScope())) {
                continue;
            }

            $metadata = $this->oauthFacade->getServerMetadata();
            $response = new JsonResponse(['error' => 'insufficient_scope'], Response::HTTP_FORBIDDEN);
            $response->headers->set('WWW-Authenticate', sprintf('Bearer error="insufficient_scope", scope="%s", resource_metadata="%s"', $tool->requiredScope()->value, $metadata->protectedResourceMetadataUrl));

            return $response;
        }

        return null;
    }
}
