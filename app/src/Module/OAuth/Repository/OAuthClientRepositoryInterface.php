<?php

declare(strict_types=1);

namespace App\Module\OAuth\Repository;

use App\Shared\DTO\OAuth\OAuthClientDTO;

interface OAuthClientRepositoryInterface
{
    public function findByClientId(string $clientId): ?OAuthClientDTO;

    public function recordConsent(string $clientId, string $clientName, \DateTimeImmutable $at): void;

    public function deleteWithoutGrantsConsentedBefore(\DateTimeImmutable $cutoff): int;
}
