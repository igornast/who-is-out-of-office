<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use Psr\Log\LoggerInterface;

class RevokeTokenCommandHandler
{
    public function __construct(
        private readonly OAuthTokenRepositoryInterface $tokenRepository,
        private readonly OAuthGrantRepositoryInterface $grantRepository,
        private readonly OAuthAuthorizationCodeRepositoryInterface $codeRepository,
        private readonly LoggerInterface $logger,
        private readonly OAuthTokenGenerator $tokenGenerator,
    ) {
    }

    public function handle(#[\SensitiveParameter] string $rawToken, string $clientId): void
    {
        $grantId = $this->tokenRepository->findGrantIdByTokenHash($this->tokenGenerator->hash($rawToken));
        if (null === $grantId) {
            return;
        }
        $grant = $this->grantRepository->findById($grantId);
        if (null === $grant || $grant->clientId !== $clientId) {
            return;
        }
        $this->grantRepository->beginTransaction();
        try {
            $this->grantRepository->delete($grantId);
            $this->codeRepository->deleteUnusedForUserAndClient($grant->userId, $grant->clientId);
            $this->grantRepository->commit();
        } catch (\Throwable $exception) {
            try {
                $this->grantRepository->rollback();
            } catch (\Throwable) {
            }
            throw $exception;
        }
        $this->logger->info('[OAUTH][REVOKE]', ['grant_id' => $grantId]);
    }
}
