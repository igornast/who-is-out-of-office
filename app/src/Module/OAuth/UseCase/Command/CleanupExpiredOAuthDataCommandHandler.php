<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class CleanupExpiredOAuthDataCommandHandler
{
    public function __construct(
        private readonly OAuthAuthorizationCodeRepositoryInterface $codeRepository,
        private readonly OAuthTokenRepositoryInterface $tokenRepository,
        private readonly OAuthGrantRepositoryInterface $grantRepository,
        private readonly OAuthClientRepositoryInterface $clientRepository,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(): int
    {
        $now = $this->clock->now();
        $removed = $this->codeRepository->deleteExpiredOrUsedBefore($now);
        $removed += $this->tokenRepository->deleteExpired($now);
        $removed += $this->grantRepository->deleteWithoutLiveTokens($now);
        $removed += $this->clientRepository->deleteWithoutGrantsConsentedBefore($now->modify('-24 hours'));

        $this->logger->info(sprintf('[OAUTH][CLEANUP]: removed %d rows.', $removed));

        return $removed;
    }
}
