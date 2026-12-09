<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\UseCase\Command\RevokeTokenCommandHandler;
use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Psr\Log\LoggerInterface;

function tokenRevokeGrant(): OAuthGrantDTO
{
    return new OAuthGrantDTO('grant', 'user', 'client', 'Client', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable());
}

it('revokes a matching client token and cleans unused codes', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findGrantIdByTokenHash')->andReturn('grant');
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(tokenRevokeGrant());
    $grants->expects('beginTransaction');
    $grants->expects('delete')->with('grant');
    $grants->expects('commit');
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->with('user', 'client');
    $logger = mock(LoggerInterface::class);
    $logger->expects('info')->with('[OAUTH][REVOKE]', ['grant_id' => 'grant']);

    (new RevokeTokenCommandHandler($tokens, $grants, $codes, $logger, $generator))->handle('raw', 'client');
});

it('rolls back token revocation when deleting unused codes fails', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findGrantIdByTokenHash')->andReturn('grant');
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(tokenRevokeGrant());
    $grants->expects('beginTransaction');
    $grants->expects('delete')->with('grant');
    $grants->expects('commit')->never();
    $grants->expects('rollback');
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->andThrow(new RuntimeException('race'));

    expect(fn () => (new RevokeTokenCommandHandler($tokens, $grants, $codes, mock(LoggerInterface::class), $generator))->handle('raw', 'client'))->toThrow(RuntimeException::class, 'race');
});

it('does not revoke another client token', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findGrantIdByTokenHash')->andReturn('grant');
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(tokenRevokeGrant());
    $grants->expects('delete')->never();
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->never();

    (new RevokeTokenCommandHandler($tokens, $grants, $codes, mock(LoggerInterface::class), $generator))->handle('raw', 'other-client');
});

it('ignores an unknown token', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findGrantIdByTokenHash')->andReturnNull();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');

    (new RevokeTokenCommandHandler($tokens, mock(OAuthGrantRepositoryInterface::class), mock(OAuthAuthorizationCodeRepositoryInterface::class), mock(LoggerInterface::class), $generator))->handle('raw', 'client');
});

it('returns normally when the matching grant disappears during revocation', function (): void {
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findGrantIdByTokenHash')->andReturn('grant');
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturnNull();
    $grants->expects('delete')->never();
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->never();
    $logger = mock(LoggerInterface::class);
    $logger->expects('info')->never();

    (new RevokeTokenCommandHandler($tokens, $grants, $codes, $logger, $generator))->handle('raw', 'client');
});

it('rethrows the original token revocation failure when rollback also fails', function (): void {
    $original = new RuntimeException('code cleanup failed');
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('findGrantIdByTokenHash')->andReturn('grant');
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(tokenRevokeGrant());
    $grants->expects('beginTransaction');
    $grants->expects('delete')->with('grant');
    $grants->expects('rollback')->andThrow(new LogicException('rollback failed'));
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->andThrow($original);

    expect(fn () => (new RevokeTokenCommandHandler($tokens, $grants, $codes, mock(LoggerInterface::class), $generator))->handle('raw', 'client'))
        ->toThrow(RuntimeException::class, 'code cleanup failed');
});
