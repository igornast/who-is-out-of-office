<?php

declare(strict_types=1);

namespace App\Module\OAuth\Repository;

use App\Shared\Enum\OAuthScopeEnum;

interface OAuthAuthorizationCodeRepositoryInterface
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function save(string $codeHash, string $userId, string $clientId, string $redirectUri, string $codeChallenge, array $scopes, string $resource, \DateTimeImmutable $expiresAt): void;

    public function findByHashForUpdate(string $codeHash): ?\App\Shared\DTO\OAuth\OAuthAuthorizationCodeDTO;

    public function markUsed(string $id, string $grantId, \DateTimeImmutable $at): void;

    public function deleteUnusedForUserAndClient(string $userId, string $clientId): int;

    public function deleteExpiredOrUsedBefore(\DateTimeImmutable $cutoff): int;

    public function beginTransaction(): void;

    public function commit(): void;

    public function rollback(): void;
}
