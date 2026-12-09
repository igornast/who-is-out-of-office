<?php

declare(strict_types=1);

namespace App\Module\OAuth\Repository;

use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\Enum\OAuthScopeEnum;

interface OAuthGrantRepositoryInterface
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function upsert(string $userId, string $clientId, array $scopes, string $resource): OAuthGrantDTO;

    public function findById(string $id): ?OAuthGrantDTO;

    /** @return list<OAuthGrantDTO> */
    public function findForUser(string $userId): array;

    public function delete(string $grantId): void;

    public function deleteAllForUser(string $userId): int;

    public function deleteWithoutLiveTokens(\DateTimeImmutable $now): int;

    public function touchLastUsed(string $grantId, \DateTimeImmutable $now): void;

    public function beginTransaction(): void;

    public function commit(): void;

    public function rollback(): void;
}
