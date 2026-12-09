<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\UseCase\Command\IssueAuthorizationCodeCommandHandler;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use Psr\Clock\ClockInterface;

it('stores only the hash and persists the requested scopes for sixty seconds', function (): void {
    $repository = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clock = mock(ClockInterface::class);
    $generator = mock(OAuthTokenGenerator::class);
    $now = new DateTimeImmutable('2026-01-01 10:00:00');
    $clock->expects('now')->andReturn($now);
    $generator->expects('generate')->once()->with(OAuthTokenGenerator::AUTHORIZATION_CODE_PREFIX)->andReturn(['raw' => 'ooo_ac_raw', 'hash' => 'hash-only']);
    $clients->expects('recordConsent')->once()->globally()->ordered()->with('client', 'Client name', $now);
    $repository->expects('save')->once()->globally()->ordered()->withArgs(fn (...$args): bool => 'hash-only' === $args[0] && 'user' === $args[1] && [OAuthScopeEnum::LeaveRead] === $args[5] && $now->modify('+60 seconds') == $args[7] && !in_array('ooo_ac_raw', $args, true));

    $raw = (new IssueAuthorizationCodeCommandHandler($repository, $clients, $clock, $generator))->handle(new IssueAuthorizationCodeCommand('user', 'client', 'Client name', 'https://client.example/cb', str_repeat('a', 43), [OAuthScopeEnum::LeaveRead], 'https://whoisooo.test/mcp'));

    expect($raw)->toBe('ooo_ac_raw');
});
