<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\UseCase\Command\CleanupExpiredOAuthDataCommandHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

it('deletes expired OAuth data with the configured cutoffs and returns the total', function (): void {
    $now = new DateTimeImmutable('2026-01-02 03:15:00');
    $clock = new MockClock($now);
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $clients = mock(OAuthClientRepositoryInterface::class);
    $logger = mock(LoggerInterface::class);

    $codes->expects('deleteExpiredOrUsedBefore')->withArgs(fn (DateTimeImmutable $cutoff): bool => $cutoff == $now)->andReturn(2);
    $tokens->expects('deleteExpired')->withArgs(fn (DateTimeImmutable $cutoff): bool => $cutoff == $now)->andReturn(3);
    $grants->expects('deleteWithoutLiveTokens')->withArgs(fn (DateTimeImmutable $cutoff): bool => $cutoff == $now)->andReturn(4);
    $clients->expects('deleteWithoutGrantsConsentedBefore')->withArgs(fn (DateTimeImmutable $cutoff): bool => $cutoff == $now->modify('-24 hours'))->andReturn(5);
    $logger->expects('info')->with('[OAUTH][CLEANUP]: removed 14 rows.');

    $handler = new CleanupExpiredOAuthDataCommandHandler($codes, $tokens, $grants, $clients, $clock, $logger);

    expect($handler->handle())->toBe(14);
});
