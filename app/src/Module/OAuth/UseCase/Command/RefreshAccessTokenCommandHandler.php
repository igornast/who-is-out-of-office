<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Module\OAuth\Service\TokenPairIssuer;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Handler\OAuth\Command\RefreshAccessTokenCommand;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class RefreshAccessTokenCommandHandler
{
    public function __construct(
        private readonly OAuthTokenRepositoryInterface $tokenRepository,
        private readonly OAuthClientRepositoryInterface $clientRepository,
        private readonly OAuthGrantRepositoryInterface $grantRepository,
        private readonly OAuthUserEligibility $eligibility,
        private readonly TokenPairIssuer $tokenPairIssuer,
        private readonly OAuthServerConfig $config,
        private readonly ClockInterface $clock,
        private readonly OAuthTokenGenerator $tokenGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(RefreshAccessTokenCommand $command): OAuthTokenPairDTO
    {
        if (null === $this->clientRepository->findByClientId($command->clientId)) {
            throw new OAuthErrorException('invalid_client', 'Unknown client.', 401);
        }
        $committed = false;
        $this->tokenRepository->beginTransaction();
        try {
            $token = $this->tokenRepository->findRefreshTokenByHashForUpdate($this->tokenGenerator->hash($command->refreshToken));
            if (null === $token || $token->clientId !== $command->clientId) {
                throw new OAuthErrorException('invalid_grant', 'Invalid refresh token.');
            }
            if (null !== $token->rotatedAt) {
                $this->grantRepository->delete($token->grantId);
                $this->tokenRepository->commit();
                $committed = true;
                $this->logger->error('[OAUTH][REFRESH-REUSE]', ['grant_id' => $token->grantId]);
                throw new OAuthErrorException('invalid_grant', 'Invalid refresh token.');
            }
            $now = $this->clock->now();
            if ($token->expiresAt <= $now) {
                throw new OAuthErrorException('invalid_grant', 'Invalid refresh token.');
            }
            if (null !== $command->resource && !$this->config->isCanonicalResource($command->resource)) {
                throw new OAuthErrorException('invalid_target', 'Invalid resource.');
            }
            $scopes = $token->scopes;
            if (null !== $command->scope) {
                try {
                    $scopes = OAuthScopeEnum::fromSpaceSeparated($command->scope);
                } catch (\ValueError) {
                    throw new OAuthErrorException('invalid_scope', 'Requested scope exceeds the originally granted scope.');
                }
                if ([] === $scopes) {
                    throw new OAuthErrorException('invalid_scope', 'Requested scope exceeds the originally granted scope.');
                }
                foreach ($scopes as $scope) {
                    if (!in_array($scope, $token->scopes, true)) {
                        throw new OAuthErrorException('invalid_scope', 'Requested scope exceeds the originally granted scope.');
                    }
                }
            }
            if (!$this->eligibility->isEligible($token->userId)) {
                $this->grantRepository->deleteAllForUser($token->userId);
                $this->tokenRepository->commit();
                $committed = true;
                throw new OAuthErrorException('invalid_grant', 'User is not eligible.');
            }

            $this->tokenRepository->markRefreshTokenRotated($token->id, $now);
            $this->tokenRepository->deleteAccessTokensForGrant($token->grantId);
            $pair = $this->tokenPairIssuer->issue($token->grantId, $scopes);
            $this->tokenRepository->commit();
            $committed = true;

            return $pair;
        } catch (OAuthErrorException $exception) {
            if (!$committed) {
                try {
                    $this->tokenRepository->rollback();
                } catch (\Throwable) {
                }
            }
            throw $exception;
        } catch (\Throwable $exception) {
            try {
                $this->tokenRepository->rollback();
            } catch (\Throwable) {
            }
            throw $exception;
        }
    }
}
