<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use Psr\Clock\ClockInterface;

class IssueAuthorizationCodeCommandHandler
{
    public function __construct(
        private readonly OAuthAuthorizationCodeRepositoryInterface $codeRepository,
        private readonly OAuthClientRepositoryInterface $clientRepository,
        private readonly ClockInterface $clock,
        private readonly OAuthTokenGenerator $tokenGenerator,
    ) {
    }

    public function handle(IssueAuthorizationCodeCommand $command): string
    {
        $token = $this->tokenGenerator->generate(OAuthTokenGenerator::AUTHORIZATION_CODE_PREFIX);
        $now = $this->clock->now();
        $this->clientRepository->recordConsent($command->clientId, $command->clientName, $now);
        $this->codeRepository->save(
            $token['hash'],
            $command->userId,
            $command->clientId,
            $command->redirectUri,
            $command->codeChallenge,
            $command->scopes,
            $command->resource,
            $now->modify(sprintf('+%d seconds', OAuthServerConfig::AUTHORIZATION_CODE_TTL_SECONDS)),
        );

        return $token['raw'];
    }
}
