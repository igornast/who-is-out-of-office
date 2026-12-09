<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Query;

use App\Module\OAuth\Service\OAuthServerConfig;
use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;
use App\Shared\Enum\OAuthScopeEnum;

class GetServerMetadataQueryHandler
{
    public function __construct(private readonly OAuthServerConfig $config)
    {
    }

    public function handle(): OAuthServerMetadataDTO
    {
        $this->config->assertUsable();
        $scopes = array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, OAuthServerConfig::V1_DEFAULT_SCOPES);

        return new OAuthServerMetadataDTO(
            issuer: $this->config->issuer(),
            resource: $this->config->resource(),
            authorizationEndpoint: $this->config->authorizationEndpoint(),
            tokenEndpoint: $this->config->tokenEndpoint(),
            revocationEndpoint: $this->config->revocationEndpoint(),
            protectedResourceMetadataUrl: $this->config->protectedResourceMetadataUrl(),
            host: $this->config->host(),
            defaultScopes: $scopes,
            supportedScopes: $scopes,
        );
    }
}
