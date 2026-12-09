<?php

declare(strict_types=1);

namespace App\Module\OAuth;

use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\UseCase\Command\CleanupExpiredOAuthDataCommandHandler;
use App\Module\OAuth\UseCase\Query\GetServerMetadataQueryHandler;
use App\Module\OAuth\UseCase\Command\IssueAuthorizationCodeCommandHandler;
use App\Module\OAuth\UseCase\Command\ExchangeAuthorizationCodeCommandHandler;
use App\Module\OAuth\UseCase\Command\RefreshAccessTokenCommandHandler;
use App\Module\OAuth\UseCase\Command\RevokeAllGrantsForUserCommandHandler;
use App\Module\OAuth\UseCase\Command\RevokeGrantCommandHandler;
use App\Module\OAuth\UseCase\Command\RevokeTokenCommandHandler;
use App\Module\OAuth\UseCase\Query\GetUserGrantsQueryHandler;
use App\Module\OAuth\UseCase\Query\ValidateAccessTokenQueryHandler;
use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\RefreshAccessTokenCommand;

final class OAuthFacade implements OAuthFacadeInterface
{
    public function __construct(
        private readonly OAuthServerConfig $config,
        private readonly GetServerMetadataQueryHandler $getServerMetadataQueryHandler,
        private readonly IssueAuthorizationCodeCommandHandler $issueAuthorizationCodeCommandHandler,
        private readonly ExchangeAuthorizationCodeCommandHandler $exchangeAuthorizationCodeCommandHandler,
        private readonly RefreshAccessTokenCommandHandler $refreshAccessTokenCommandHandler,
        private readonly RevokeTokenCommandHandler $revokeTokenCommandHandler,
        private readonly RevokeGrantCommandHandler $revokeGrantCommandHandler,
        private readonly RevokeAllGrantsForUserCommandHandler $revokeAllGrantsForUserCommandHandler,
        private readonly ValidateAccessTokenQueryHandler $validateAccessTokenQueryHandler,
        private readonly GetUserGrantsQueryHandler $getUserGrantsQueryHandler,
        private readonly CleanupExpiredOAuthDataCommandHandler $cleanupExpiredOAuthDataCommandHandler,
    ) {
    }

    public function assertServerUsable(): void
    {
        $this->config->assertUsable();
    }

    public function getServerMetadata(): OAuthServerMetadataDTO
    {
        return $this->getServerMetadataQueryHandler->handle();
    }

    public function issueAuthorizationCode(IssueAuthorizationCodeCommand $command): string
    {
        return $this->issueAuthorizationCodeCommandHandler->handle($command);
    }

    public function exchangeAuthorizationCode(ExchangeAuthorizationCodeCommand $command): OAuthTokenPairDTO
    {
        return $this->exchangeAuthorizationCodeCommandHandler->handle($command);
    }

    public function refreshAccessToken(RefreshAccessTokenCommand $command): OAuthTokenPairDTO
    {
        return $this->refreshAccessTokenCommandHandler->handle($command);
    }

    public function revokeToken(#[\SensitiveParameter] string $rawToken, string $clientId): void
    {
        $this->revokeTokenCommandHandler->handle($rawToken, $clientId);
    }

    public function validateAccessToken(#[\SensitiveParameter] string $rawToken): ?OAuthAccessTokenDTO
    {
        return $this->validateAccessTokenQueryHandler->handle($rawToken);
    }

    /** @return list<OAuthGrantDTO> */
    public function getGrantsForUser(string $userId): array
    {
        return $this->getUserGrantsQueryHandler->handle($userId);
    }

    public function revokeGrant(string $grantId, string $userId): bool
    {
        return $this->revokeGrantCommandHandler->handle($grantId, $userId);
    }

    public function revokeAllGrantsForUser(string $userId): int
    {
        return $this->revokeAllGrantsForUserCommandHandler->handle($userId);
    }

    public function cleanupExpired(): int
    {
        return $this->cleanupExpiredOAuthDataCommandHandler->handle();
    }
}
