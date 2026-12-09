<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

use App\Infrastructure\Doctrine\Entity\OAuthGrant;
use App\Shared\Enum\OAuthScopeEnum;

class OAuthGrantDTO
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $id,
        public string $userId,
        public string $clientId,
        public string $clientName,
        public array $scopes,
        public string $resource,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {
    }

    public static function fromEntity(OAuthGrant $grant): self
    {
        return new self(
            id: $grant->id->toString(),
            userId: $grant->user->id->toString(),
            clientId: $grant->oauthClient->clientId,
            clientName: $grant->oauthClient->clientName,
            scopes: array_map(static fn (string $scope): OAuthScopeEnum => OAuthScopeEnum::from($scope), $grant->scopes),
            resource: $grant->resource,
            createdAt: $grant->getCreatedAt(),
            lastUsedAt: $grant->lastUsedAt,
        );
    }

    public function clientHost(): ?string
    {
        if (!str_starts_with($this->clientId, 'https://')) {
            return null;
        }

        $host = parse_url($this->clientId, PHP_URL_HOST);

        return is_string($host) ? $host : null;
    }
}
