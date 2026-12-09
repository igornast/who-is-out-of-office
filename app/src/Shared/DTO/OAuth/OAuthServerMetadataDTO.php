<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

class OAuthServerMetadataDTO
{
    /**
     * @param list<string> $defaultScopes
     * @param list<string> $supportedScopes
     */
    public function __construct(
        public string $issuer,
        public string $resource,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $revocationEndpoint,
        public string $protectedResourceMetadataUrl,
        public string $host,
        public array $defaultScopes,
        public array $supportedScopes,
    ) {
    }
}
