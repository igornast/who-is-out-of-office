<?php

declare(strict_types=1);

namespace App\Shared\Facade;

use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\RefreshAccessTokenCommand;

interface OAuthFacadeInterface
{
    public function assertServerUsable(): void;

    public function getServerMetadata(): OAuthServerMetadataDTO;

    public function issueAuthorizationCode(IssueAuthorizationCodeCommand $command): string;

    public function exchangeAuthorizationCode(ExchangeAuthorizationCodeCommand $command): OAuthTokenPairDTO;

    public function refreshAccessToken(RefreshAccessTokenCommand $command): OAuthTokenPairDTO;

    public function revokeToken(#[\SensitiveParameter] string $rawToken, string $clientId): void;

    public function validateAccessToken(#[\SensitiveParameter] string $rawToken): ?OAuthAccessTokenDTO;

    /** @return list<OAuthGrantDTO> */
    public function getGrantsForUser(string $userId): array;

    public function revokeGrant(string $grantId, string $userId): bool;

    public function revokeAllGrantsForUser(string $userId): int;

    public function cleanupExpired(): int;
}
