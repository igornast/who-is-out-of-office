<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;
use App\Tests\_fixtures\FixtureInterface;

class OAuthServerMetadataDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthServerMetadataDTO
    {
        return new OAuthServerMetadataDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        return [
            'issuer' => 'https://whoisooo.test',
            'resource' => 'https://whoisooo.test/mcp',
            'authorizationEndpoint' => 'https://whoisooo.test/oauth/authorize',
            'tokenEndpoint' => 'https://whoisooo.test/oauth/token',
            'revocationEndpoint' => 'https://whoisooo.test/oauth/revoke',
            'protectedResourceMetadataUrl' => 'https://whoisooo.test/.well-known/oauth-protected-resource/mcp',
            'host' => 'whoisooo.test',
            'defaultScopes' => ['leave:read', 'leave:write'],
            'supportedScopes' => ['leave:read', 'leave:write'],
        ];
    }
}
