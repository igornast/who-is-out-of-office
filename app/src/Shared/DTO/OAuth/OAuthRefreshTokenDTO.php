<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

use App\Infrastructure\Doctrine\Entity\OAuthRefreshToken;
use App\Shared\Enum\OAuthScopeEnum;

class OAuthRefreshTokenDTO
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $id,
        public string $grantId,
        public string $clientId,
        public string $userId,
        public array $scopes,
        public string $resource,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $rotatedAt = null,
    ) {
    }

    public static function fromEntity(OAuthRefreshToken $token): self
    {
        return new self(
            id: $token->id->toString(),
            grantId: $token->oauthGrant->id->toString(),
            clientId: $token->oauthGrant->oauthClient->clientId,
            userId: $token->oauthGrant->user->id->toString(),
            scopes: array_map(static fn (string $scope): OAuthScopeEnum => OAuthScopeEnum::from($scope), $token->scopes),
            resource: $token->oauthGrant->resource,
            expiresAt: $token->expiresAt,
            rotatedAt: $token->rotatedAt,
        );
    }
}
