<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Shared\Exception\OAuthGrantNotFoundException;
use Psr\Log\LoggerInterface;

class RevokeGrantCommandHandler
{
    public function __construct(
        private readonly OAuthGrantRepositoryInterface $grantRepository,
        private readonly OAuthAuthorizationCodeRepositoryInterface $codeRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(string $grantId, string $userId): bool
    {
        $grant = $this->grantRepository->findById($grantId);
        if (null === $grant || $grant->userId !== $userId) {
            throw new OAuthGrantNotFoundException();
        }
        $this->grantRepository->beginTransaction();
        try {
            $this->grantRepository->delete($grantId);
            $this->codeRepository->deleteUnusedForUserAndClient($userId, $grant->clientId);
            $this->grantRepository->commit();
        } catch (\Throwable $exception) {
            try {
                $this->grantRepository->rollback();
            } catch (\Throwable) {
            }
            throw $exception;
        }
        $this->logger->info('[OAUTH][REVOKE]', ['grant_id' => $grantId]);

        return true;
    }
}
