<?php

declare(strict_types=1);

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Module\OAuth\Service\TokenPairIssuer;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\UseCase\Command\RefreshAccessTokenCommandHandler;
use App\Shared\DTO\OAuth\OAuthClientDTO;
use App\Shared\DTO\OAuth\OAuthRefreshTokenDTO;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Handler\OAuth\Command\RefreshAccessTokenCommand;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

function refreshToken(?DateTimeImmutable $rotatedAt = null, ?DateTimeImmutable $expiresAt = null, ?array $scopes = null): OAuthRefreshTokenDTO
{
    return new OAuthRefreshTokenDTO('refresh', 'grant', 'client', 'user', $scopes ?? [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'http://localhost/mcp', $expiresAt ?? new DateTimeImmutable('+1 day'), $rotatedAt);
}

it('rotates a refresh token and persists a narrowed scope', function (): void {
    $now = new DateTimeImmutable();
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken(scopes: [OAuthScopeEnum::LeaveRead]));
    $order = [];
    $tokens->expects('markRefreshTokenRotated')->with('refresh', Mockery::type(DateTimeImmutable::class))->andReturnUsing(static function () use (&$order): void {
        $order[] = 'mark';
    });
    $tokens->expects('deleteAccessTokensForGrant')->with('grant')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'delete';
    });
    $tokens->expects('commit')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'commit';
    });
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', $now, $now));
    $issuer = mock(TokenPairIssuer::class);
    $issuer->expects('issue')->with('grant', [OAuthScopeEnum::LeaveRead])->andReturnUsing(static function () use (&$order): OAuthTokenPairDTO {
        $order[] = 'issue';

        return new OAuthTokenPairDTO('at', 'rt', 900, [OAuthScopeEnum::LeaveRead]);
    });
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->never();
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->with('user')->andReturnTrue();
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn($now);

    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $pair = (new RefreshAccessTokenCommandHandler($tokens, $clients, mock(OAuthGrantRepositoryInterface::class), $eligibility, $issuer, $config, $clock, $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'client', 'leave:read'));

    expect($pair->scopes)->toBe([OAuthScopeEnum::LeaveRead])->and($order)->toBe(['mark', 'delete', 'issue', 'commit']);
});

it('revokes and commits a reused token only for the matching client', function (): void {
    $order = [];
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken(new DateTimeImmutable('-1 minute')));
    $tokens->expects('rollback')->never();
    $tokens->expects('commit')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'commit';
    });
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('delete')->with('grant')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'delete';
    });
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $logger = mock(LoggerInterface::class);
    $logger->expects('error')->with('[OAUTH][REFRESH-REUSE]', ['grant_id' => 'grant'])->andReturnUsing(static function () use (&$order): void {
        $order[] = 'log';
    });
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $handler = new RefreshAccessTokenCommandHandler($tokens, $clients, $grants, mock(OAuthUserEligibility::class), mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), mock(ClockInterface::class), $generator, $logger);

    expect(fn () => $handler->handle(new RefreshAccessTokenCommand('raw', 'client')))->toThrow(OAuthErrorException::class, 'Invalid refresh token.');
    expect($order)->toBe(['delete', 'commit', 'log']);
});

it('refuses a wider scope on refresh', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken(scopes: [OAuthScopeEnum::LeaveRead]));
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    $issuer = mock(TokenPairIssuer::class);
    $issuer->expects('issue')->never();
    $handler = new RefreshAccessTokenCommandHandler($tokens, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), $issuer, mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class));

    expect(fn () => $handler->handle(new RefreshAccessTokenCommand('raw', 'client', 'leave:write')))->toThrow(OAuthErrorException::class, 'Requested scope exceeds the originally granted scope.');
});

it('refuses an unknown scope on refresh', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken());
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    expect(fn () => (new RefreshAccessTokenCommandHandler($tokens, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'client', 'leave:unknown')))
        ->toThrow(OAuthErrorException::class, 'Requested scope exceeds the originally granted scope.');
});

it('refuses a whitespace-only scope on refresh', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken());
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    $issuer = mock(TokenPairIssuer::class);
    $issuer->expects('issue')->never();

    expect(fn () => (new RefreshAccessTokenCommandHandler($tokens, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), $issuer, mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'client', '   ')))
        ->toThrow(OAuthErrorException::class, 'Requested scope exceeds the originally granted scope.');
});

it('does not revoke a rotated token presented by another client', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken(new DateTimeImmutable('-1 minute')));
    $tokens->expects('commit')->never();
    $tokens->expects('markRefreshTokenRotated')->never();
    $tokens->expects('deleteAccessTokensForGrant')->never();
    $tokens->expects('rollback');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('delete')->never();
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');

    expect(fn () => (new RefreshAccessTokenCommandHandler($tokens, $clients, $grants, mock(OAuthUserEligibility::class), mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), mock(ClockInterface::class), $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'other-client')))
        ->toThrow(OAuthErrorException::class);
});

it('revokes all grants and commits when the refresh user is ineligible', function (): void {
    $order = [];
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken());
    $tokens->expects('commit')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'commit';
    });
    $tokens->expects('rollback')->never();
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('deleteAllForUser')->with('user')->andReturnUsing(static function () use (&$order): int {
        $order[] = 'deleteAll';

        return 1;
    });
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->with('user')->andReturnFalse();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());

    expect(fn () => (new RefreshAccessTokenCommandHandler($tokens, $clients, $grants, $eligibility, mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'client')))
        ->toThrow(OAuthErrorException::class, 'User is not eligible.');
    expect($order)->toBe(['deleteAll', 'commit']);
});

it('rejects an unknown refresh client with invalid_client and status 401', function (): void {
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturnNull();

    try {
        (new RefreshAccessTokenCommandHandler(mock(OAuthTokenRepositoryInterface::class), $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), mock(ClockInterface::class), mock(OAuthTokenGenerator::class), mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'unknown'));
    } catch (OAuthErrorException $exception) {
        expect($exception->error)->toBe('invalid_client')
            ->and($exception->description)->toBe('Unknown client.')
            ->and($exception->httpStatus)->toBe(401);

        return;
    }

    throw new RuntimeException('Expected an OAuth error.');
});

it('rethrows the original refresh failure when rollback also fails', function (): void {
    $original = new RuntimeException('clock failed');
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken());
    $tokens->expects('rollback')->andThrow(new LogicException('rollback failed'));
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andThrow($original);

    expect(fn () => (new RefreshAccessTokenCommandHandler($tokens, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'client')))
        ->toThrow(RuntimeException::class, 'clock failed');
});

it('rolls back and rethrows the original refresh failure', function (): void {
    $original = new RuntimeException('clock failed');
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('beginTransaction');
    $tokens->expects('findRefreshTokenByHashForUpdate')->andReturn(refreshToken());
    $tokens->expects('rollback')->once();
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(new OAuthClientDTO('db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable()));
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andThrow($original);

    expect(fn () => (new RefreshAccessTokenCommandHandler($tokens, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), mock(TokenPairIssuer::class), mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new RefreshAccessTokenCommand('raw', 'client')))
        ->toThrow(RuntimeException::class, 'clock failed');
});
