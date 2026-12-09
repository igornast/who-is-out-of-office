<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Module\OAuth\Service\PkceVerifier;
use App\Module\OAuth\Service\TokenPairIssuer;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class ExchangeAuthorizationCodeCommandHandler
{
    public function __construct(
        private readonly OAuthAuthorizationCodeRepositoryInterface $codeRepository,
        private readonly OAuthClientRepositoryInterface $clientRepository,
        private readonly OAuthGrantRepositoryInterface $grantRepository,
        private readonly OAuthTokenRepositoryInterface $tokenRepository,
        private readonly PkceVerifier $pkceVerifier,
        private readonly TokenPairIssuer $tokenPairIssuer,
        private readonly OAuthUserEligibility $eligibility,
        private readonly OAuthServerConfig $config,
        private readonly ClockInterface $clock,
        private readonly OAuthTokenGenerator $tokenGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(ExchangeAuthorizationCodeCommand $command): OAuthTokenPairDTO
    {
        if (null === $this->clientRepository->findByClientId($command->clientId)) {
            throw new OAuthErrorException('invalid_client', 'Unknown client.', 401);
        }

        $committed = false;
        $this->codeRepository->beginTransaction();
        try {
            $code = $this->codeRepository->findByHashForUpdate($this->tokenGenerator->hash($command->code));
            if (null === $code || $code->clientId !== $command->clientId) {
                throw new OAuthErrorException('invalid_grant', 'Invalid authorization code.');
            }
            if (!$this->pkceVerifier->verify($command->codeVerifier, $code->codeChallenge)) {
                throw new OAuthErrorException('invalid_grant', 'Invalid authorization code.');
            }
            if (null !== $code->usedAt) {
                if (null !== $code->grantId) {
                    $this->grantRepository->delete($code->grantId);
                }
                $this->codeRepository->commit();
                $committed = true;
                $this->logger->error('[OAUTH][CODE-REUSE]', ['grant_id' => $code->grantId]);
                throw new OAuthErrorException('invalid_grant', 'Invalid authorization code.');
            }
            $now = $this->clock->now();
            if ($code->expiresAt <= $now || $code->redirectUri !== $command->redirectUri) {
                throw new OAuthErrorException('invalid_grant', 'Invalid authorization code.');
            }
            if (null !== $command->resource && !$this->config->isCanonicalResource($command->resource)) {
                throw new OAuthErrorException('invalid_target', 'Invalid resource.');
            }
            if (!$this->eligibility->isEligible($code->userId)) {
                $this->grantRepository->deleteAllForUser($code->userId);
                $this->codeRepository->commit();
                $committed = true;
                throw new OAuthErrorException('invalid_grant', 'User is not eligible.');
            }

            $grant = $this->grantRepository->upsert($code->userId, $code->clientId, $code->scopes, $code->resource);
            $this->tokenRepository->deleteTokensForGrant($grant->id);
            $pair = $this->tokenPairIssuer->issue($grant->id, $code->scopes);
            $this->codeRepository->markUsed($code->id, $grant->id, $now);
            $this->codeRepository->commit();
            $committed = true;

            return $pair;
        } catch (OAuthErrorException $exception) {
            if (!$committed) {
                try {
                    $this->codeRepository->rollback();
                } catch (\Throwable) {
                }
            }
            throw $exception;
        } catch (\Throwable $exception) {
            try {
                $this->codeRepository->rollback();
            } catch (\Throwable) {
            }
            throw $exception;
        }
    }
}
