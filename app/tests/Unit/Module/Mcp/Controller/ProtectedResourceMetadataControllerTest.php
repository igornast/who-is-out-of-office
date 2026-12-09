<?php

declare(strict_types=1);

use App\Module\Mcp\Controller\ProtectedResourceMetadataController;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

it('answers 503 and logs when protected resource metadata is unavailable', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('getServerMetadata')->andThrow(new OAuthServerMisconfiguredException());
    $logger = mock(LoggerInterface::class);
    $logger->expects('error')->once()->withArgs(fn (string $message, array $context): bool => '[OAUTH][CONFIG]: Protected resource metadata unavailable, OAuth server misconfigured.' === $message && isset($context['exception']));

    $response = new ProtectedResourceMetadataController($facade, $logger)(Request::create('/.well-known/oauth-protected-resource/mcp'));

    expect($response->getStatusCode())->toBe(503)
        ->and(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR))->toBe([
            'error' => 'server_error',
            'error_description' => 'OAuth server is unavailable.',
        ]);
});
