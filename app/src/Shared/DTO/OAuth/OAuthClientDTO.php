<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

use App\Infrastructure\Doctrine\Entity\OAuthClient;

class OAuthClientDTO
{
    public function __construct(
        public string $id,
        public string $clientId,
        public string $clientName,
        public \DateTimeImmutable $lastConsentedAt,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    public static function fromEntity(OAuthClient $client): self
    {
        return new self(
            id: $client->id->toString(),
            clientId: $client->clientId,
            clientName: $client->clientName,
            lastConsentedAt: $client->lastConsentedAt,
            createdAt: $client->getCreatedAt(),
        );
    }
}
