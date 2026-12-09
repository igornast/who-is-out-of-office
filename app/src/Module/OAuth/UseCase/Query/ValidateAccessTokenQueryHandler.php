<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Query;

use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use Psr\Clock\ClockInterface;

class ValidateAccessTokenQueryHandler
{
    public function __construct(
        private readonly OAuthTokenRepositoryInterface $tokenRepository,
        private readonly OAuthGrantRepositoryInterface $grantRepository,
        private readonly OAuthUserEligibility $eligibility,
        private readonly OAuthServerConfig $config,
        private readonly ClockInterface $clock,
        private readonly OAuthTokenGenerator $tokenGenerator,
    ) {
    }

    public function handle(#[\SensitiveParameter] string $rawToken): ?OAuthAccessTokenDTO
    {
        $token = $this->tokenRepository->findAccessTokenByHash($this->tokenGenerator->hash($rawToken));
        if (null === $token || $token->expiresAt <= $this->clock->now() || !$this->config->isCanonicalResource($token->resource)) {
            return null;
        }
        if (!$this->eligibility->isEligible($token->userId)) {
            $this->grantRepository->beginTransaction();
            try {
                $this->grantRepository->deleteAllForUser($token->userId);
                $this->grantRepository->commit();
            } catch (\Throwable $exception) {
                try {
                    $this->grantRepository->rollback();
                } catch (\Throwable) {
                }
                throw $exception;
            }

            return null;
        }
        $this->grantRepository->touchLastUsed($token->grantId, $this->clock->now());

        return $token;
    }
}
