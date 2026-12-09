<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

use App\Infrastructure\Doctrine\Entity\OAuthAccessToken;
use App\Shared\Enum\OAuthScopeEnum;

class OAuthAccessTokenDTO
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $grantId,
        public string $userId,
        public string $userEmail,
        public string $clientId,
        public string $resource,
        public array $scopes,
        public \DateTimeImmutable $expiresAt,
    ) {
    }

    public static function fromEntity(OAuthAccessToken $token): self
    {
        return new self(
            grantId: $token->oauthGrant->id->toString(),
            userId: $token->oauthGrant->user->id->toString(),
            userEmail: $token->oauthGrant->user->email,
            clientId: $token->oauthGrant->oauthClient->clientId,
            resource: $token->oauthGrant->resource,
            scopes: array_map(static fn (string $scope): OAuthScopeEnum => OAuthScopeEnum::from($scope), $token->scopes),
            expiresAt: $token->expiresAt,
        );
    }
}
