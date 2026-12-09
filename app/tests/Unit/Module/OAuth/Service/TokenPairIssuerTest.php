<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Service\TokenPairIssuer;
use App\Shared\Enum\OAuthScopeEnum;
use Psr\Clock\ClockInterface;

it('generates opaque tokens, stores hashes, scopes and lifetimes', function (): void {
    $clock = mock(ClockInterface::class);
    $now = new DateTimeImmutable('2026-01-01 10:00:00');
    $clock->expects('now')->andReturn($now);
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('generate')->with(OAuthTokenGenerator::ACCESS_TOKEN_PREFIX)->andReturn(['raw' => 'ooo_at_raw', 'hash' => 'access-hash']);
    $generator->expects('generate')->with(OAuthTokenGenerator::REFRESH_TOKEN_PREFIX)->andReturn(['raw' => 'ooo_rt_raw', 'hash' => 'refresh-hash']);
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('saveAccessToken')->withArgs(fn (...$args): bool => 'grant' === $args[0] && 'access-hash' === $args[1] && [OAuthScopeEnum::LeaveRead] === $args[2] && $now->modify('+900 seconds') == $args[3]);
    $tokens->expects('saveRefreshToken')->withArgs(fn (...$args): bool => 'grant' === $args[0] && 'refresh-hash' === $args[1] && [OAuthScopeEnum::LeaveRead] === $args[2] && $now->modify('+2592000 seconds') == $args[3]);

    $pair = (new TokenPairIssuer($tokens, $generator, $clock))->issue('grant', [OAuthScopeEnum::LeaveRead]);

    expect($pair->accessToken)->toBe('ooo_at_raw')
        ->and($pair->refreshToken)->toBe('ooo_rt_raw')
        ->and($pair->expiresIn)->toBe(OAuthServerConfig::ACCESS_TOKEN_TTL_SECONDS)
        ->and($pair->scopes)->toBe([OAuthScopeEnum::LeaveRead]);
});
