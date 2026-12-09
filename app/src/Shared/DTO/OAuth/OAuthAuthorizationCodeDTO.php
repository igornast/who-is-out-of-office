<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

use App\Infrastructure\Doctrine\Entity\OAuthAuthorizationCode;
use App\Shared\Enum\OAuthScopeEnum;

class OAuthAuthorizationCodeDTO
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $id,
        public string $userId,
        public string $clientId,
        public string $redirectUri,
        public string $codeChallenge,
        public array $scopes,
        public string $resource,
        public \DateTimeImmutable $expiresAt,
        public ?string $grantId = null,
        public ?\DateTimeImmutable $usedAt = null,
    ) {
    }

    public static function fromEntity(OAuthAuthorizationCode $code): self
    {
        return new self(
            id: $code->id->toString(),
            userId: $code->user->id->toString(),
            clientId: $code->oauthClient->clientId,
            redirectUri: $code->redirectUri,
            codeChallenge: $code->codeChallenge,
            scopes: array_map(static fn (string $scope): OAuthScopeEnum => OAuthScopeEnum::from($scope), $code->scopes),
            resource: $code->resource,
            expiresAt: $code->expiresAt,
            grantId: $code->oauthGrant?->id->toString(),
            usedAt: $code->usedAt,
        );
    }
}
