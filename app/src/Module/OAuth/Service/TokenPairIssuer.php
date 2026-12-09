<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Psr\Clock\ClockInterface;

class TokenPairIssuer
{
    public function __construct(
        private readonly OAuthTokenRepositoryInterface $tokenRepository,
        private readonly OAuthTokenGenerator $tokenGenerator,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param list<OAuthScopeEnum> $scopes */
    public function issue(string $grantId, array $scopes): OAuthTokenPairDTO
    {
        $access = $this->tokenGenerator->generate(OAuthTokenGenerator::ACCESS_TOKEN_PREFIX);
        $refresh = $this->tokenGenerator->generate(OAuthTokenGenerator::REFRESH_TOKEN_PREFIX);
        $now = $this->clock->now();
        $this->tokenRepository->saveAccessToken($grantId, $access['hash'], $scopes, $now->modify(sprintf('+%d seconds', OAuthServerConfig::ACCESS_TOKEN_TTL_SECONDS)));
        $this->tokenRepository->saveRefreshToken($grantId, $refresh['hash'], $scopes, $now->modify(sprintf('+%d seconds', OAuthServerConfig::REFRESH_TOKEN_TTL_SECONDS)));

        return new OAuthTokenPairDTO($access['raw'], $refresh['raw'], OAuthServerConfig::ACCESS_TOKEN_TTL_SECONDS, $scopes);
    }
}
