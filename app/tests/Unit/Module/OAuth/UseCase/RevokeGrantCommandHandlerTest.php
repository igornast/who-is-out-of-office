<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\UseCase\Command\RevokeGrantCommandHandler;
use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Exception\OAuthGrantNotFoundException;
use Psr\Log\LoggerInterface;

function grantRevokeDto(string $user = 'user'): OAuthGrantDTO
{
    return new OAuthGrantDTO('grant', $user, 'client', 'Client', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable());
}

it('refuses another user grant without deleting it', function (): void {
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(grantRevokeDto('other'));
    $grants->expects('delete')->never();

    expect(fn () => (new RevokeGrantCommandHandler($grants, mock(OAuthAuthorizationCodeRepositoryInterface::class), mock(LoggerInterface::class)))->handle('grant', 'user'))->toThrow(OAuthGrantNotFoundException::class);
});

it('deletes a grant and its unused codes for the owner', function (): void {
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(grantRevokeDto());
    $grants->expects('beginTransaction');
    $grants->expects('delete')->with('grant');
    $grants->expects('commit');
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->with('user', 'client');
    $logger = mock(LoggerInterface::class);
    $logger->expects('info')->with('[OAUTH][REVOKE]', ['grant_id' => 'grant']);

    expect((new RevokeGrantCommandHandler($grants, $codes, $logger))->handle('grant', 'user'))->toBeTrue();
});

it('rolls back grant revocation when deleting unused codes fails', function (): void {
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(grantRevokeDto());
    $grants->expects('beginTransaction');
    $grants->expects('delete')->with('grant');
    $grants->expects('commit')->never();
    $grants->expects('rollback');
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->andThrow(new RuntimeException('race'));

    expect(fn () => (new RevokeGrantCommandHandler($grants, $codes, mock(LoggerInterface::class)))->handle('grant', 'user'))->toThrow(RuntimeException::class, 'race');
});

it('refuses an unknown grant', function (): void {
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturnNull();

    expect(fn () => (new RevokeGrantCommandHandler($grants, mock(OAuthAuthorizationCodeRepositoryInterface::class), mock(LoggerInterface::class)))->handle('grant', 'user'))->toThrow(OAuthGrantNotFoundException::class);
});

it('rethrows the original grant revocation failure when rollback also fails', function (): void {
    $original = new RuntimeException('code cleanup failed');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('findById')->andReturn(grantRevokeDto());
    $grants->expects('beginTransaction');
    $grants->expects('delete')->with('grant');
    $grants->expects('rollback')->andThrow(new LogicException('rollback failed'));
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('deleteUnusedForUserAndClient')->andThrow($original);

    expect(fn () => (new RevokeGrantCommandHandler($grants, $codes, mock(LoggerInterface::class)))->handle('grant', 'user'))
        ->toThrow(RuntimeException::class, 'code cleanup failed');
});
