<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\UseCase\Query\ValidateAccessTokenQueryHandler;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Psr\Clock\ClockInterface;

it('rolls back ineligible-user cleanup when deletion fails', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findAccessTokenByHash')->andReturn(accessTokenDto());
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('beginTransaction');
    $grants->expects('deleteAllForUser')->andThrow(new RuntimeException('delete failed'));
    $grants->expects('rollback');
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->andReturnFalse();
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->andReturnTrue();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');

    expect(fn () => (new ValidateAccessTokenQueryHandler($tokens, $grants, $eligibility, $config, $clock, $generator))->handle('raw'))
        ->toThrow(RuntimeException::class, 'delete failed');
});

function accessTokenDto(?DateTimeImmutable $expiresAt = null): OAuthAccessTokenDTO
{
    return new OAuthAccessTokenDTO('grant', 'user', 'user@example.com', 'client', 'http://localhost/mcp', [OAuthScopeEnum::LeaveRead], $expiresAt ?? new DateTimeImmutable('+1 minute'));
}

it('returns null for unknown, expired and wrong-resource tokens', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->times(2)->andReturn(new DateTimeImmutable());
    $tokens->expects('findAccessTokenByHash')->times(3)->andReturn(null, accessTokenDto(new DateTimeImmutable('-1 minute')), accessTokenDto());
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->andReturnFalse();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->times(3)->andReturn('hash');
    $handler = new ValidateAccessTokenQueryHandler($tokens, mock(OAuthGrantRepositoryInterface::class), mock(OAuthUserEligibility::class), $config, $clock, $generator);

    expect($handler->handle('unknown'))->toBeNull()
        ->and($handler->handle('expired'))->toBeNull()
        ->and($handler->handle('wrong-resource'))->toBeNull();
});

it('revokes all grants for an ineligible user and returns null', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    $tokens->expects('findAccessTokenByHash')->andReturn(accessTokenDto());
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('beginTransaction');
    $grants->expects('deleteAllForUser')->with('user')->andReturn(1);
    $grants->expects('commit');
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->with('user')->andReturnFalse();
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->andReturnTrue();

    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    expect((new ValidateAccessTokenQueryHandler($tokens, $grants, $eligibility, $config, $clock, $generator))->handle('raw'))->toBeNull();
});

it('touches the grant and returns the token scopes on success', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->twice()->andReturn(new DateTimeImmutable());
    $tokens->expects('findAccessTokenByHash')->andReturn(accessTokenDto());
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('touchLastUsed')->with('grant', Mockery::type(DateTimeImmutable::class));
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->andReturnTrue();
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->andReturnTrue();

    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    expect((new ValidateAccessTokenQueryHandler($tokens, $grants, $eligibility, $config, $clock, $generator))->handle('raw')->scopes)->toBe([OAuthScopeEnum::LeaveRead]);
});

it('rethrows the original cleanup failure when rollback also fails', function (): void {
    $original = new RuntimeException('cleanup failed');
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findAccessTokenByHash')->andReturn(accessTokenDto());
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('beginTransaction');
    $grants->expects('deleteAllForUser')->andThrow($original);
    $grants->expects('rollback')->andThrow(new LogicException('rollback failed'));
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->andReturnFalse();
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->andReturnTrue();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');

    expect(fn () => (new ValidateAccessTokenQueryHandler($tokens, $grants, $eligibility, $config, $clock, $generator))->handle('raw'))
        ->toThrow(RuntimeException::class, 'cleanup failed');
});
