<?php

declare(strict_types=1);

namespace App\Module\OAuth\Repository;

use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\DTO\OAuth\OAuthRefreshTokenDTO;
use App\Shared\Enum\OAuthScopeEnum;

interface OAuthTokenRepositoryInterface
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function saveAccessToken(string $grantId, string $tokenHash, array $scopes, \DateTimeImmutable $expiresAt): void;

    /** @param list<OAuthScopeEnum> $scopes */
    public function saveRefreshToken(string $grantId, string $tokenHash, array $scopes, \DateTimeImmutable $expiresAt): void;

    public function deleteTokensForGrant(string $grantId): void;

    public function deleteAccessTokensForGrant(string $grantId): void;

    public function findAccessTokenByHash(string $tokenHash): ?OAuthAccessTokenDTO;

    public function findRefreshTokenByHashForUpdate(string $tokenHash): ?OAuthRefreshTokenDTO;

    public function findGrantIdByTokenHash(string $tokenHash): ?string;

    public function markRefreshTokenRotated(string $id, \DateTimeImmutable $at): void;

    public function deleteExpired(\DateTimeImmutable $now): int;

    public function beginTransaction(): void;

    public function commit(): void;

    public function rollback(): void;
}
