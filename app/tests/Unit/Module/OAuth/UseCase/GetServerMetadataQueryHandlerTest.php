<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\UseCase\Query\GetServerMetadataQueryHandler;
use App\Shared\Exception\OAuthServerMisconfiguredException;

it('maps usable server configuration into metadata', function (): void {
    $metadata = (new GetServerMetadataQueryHandler(new OAuthServerConfig('https://whoisooo.test', 'prod')))->handle();

    expect($metadata->issuer)->toBe('https://whoisooo.test')
        ->and($metadata->resource)->toBe('https://whoisooo.test/mcp')
        ->and($metadata->authorizationEndpoint)->toBe('https://whoisooo.test/oauth/authorize')
        ->and($metadata->tokenEndpoint)->toBe('https://whoisooo.test/oauth/token')
        ->and($metadata->revocationEndpoint)->toBe('https://whoisooo.test/oauth/revoke')
        ->and($metadata->protectedResourceMetadataUrl)->toBe('https://whoisooo.test/.well-known/oauth-protected-resource/mcp')
        ->and($metadata->host)->toBe('whoisooo.test')
        ->and($metadata->defaultScopes)->toBe(['leave:read', 'leave:write'])
        ->and($metadata->supportedScopes)->toBe(['leave:read', 'leave:write']);
});

it('refuses metadata for an unusable server configuration', function (): void {
    (new GetServerMetadataQueryHandler(new OAuthServerConfig('http://localhost', 'prod')))->handle();
})->throws(OAuthServerMisconfiguredException::class);
