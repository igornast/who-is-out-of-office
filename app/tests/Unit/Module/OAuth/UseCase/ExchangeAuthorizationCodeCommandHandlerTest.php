<?php

declare(strict_types=1);

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Service\PkceVerifier;
use App\Module\OAuth\Service\TokenPairIssuer;
use App\Module\OAuth\UseCase\Command\ExchangeAuthorizationCodeCommandHandler;
use App\Shared\DTO\OAuth\OAuthAuthorizationCodeDTO;
use App\Shared\DTO\OAuth\OAuthClientDTO;
use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

function exchangeCode(bool $used = false): OAuthAuthorizationCodeDTO
{
    return new OAuthAuthorizationCodeDTO('code', 'user', 'client', 'https://app.example/callback', 'challenge', [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'), 'grant', $used ? new DateTimeImmutable() : null);
}

function exchangeClient(): OAuthClientDTO
{
    return new OAuthClientDTO('client-db', 'client', 'Client', new DateTimeImmutable(), new DateTimeImmutable());
}

it('does not revoke a spent code when the verifier is wrong', function (): void {
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode(true));
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $verifier = mock(PkceVerifier::class);
    $verifier->expects('verify')->andReturnFalse();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('delete')->never();
    $handler = new ExchangeAuthorizationCodeCommandHandler($codes, $clients, $grants, mock(OAuthTokenRepositoryInterface::class), $verifier, mock(TokenPairIssuer::class), mock(OAuthUserEligibility::class), mock(OAuthServerConfig::class), mock(ClockInterface::class), $generator, mock(LoggerInterface::class));

    expect(fn () => $handler->handle(new ExchangeAuthorizationCodeCommand('raw', 'client', 'https://app.example/callback', 'bad')))
        ->toThrow(OAuthErrorException::class, 'Invalid authorization code.');
});

it('deletes a reused grant and commits before throwing', function (): void {
    $order = [];
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode(true));
    $codes->expects('rollback')->never();
    $codes->expects('commit')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'commit';
    });
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $verifier = mock(PkceVerifier::class);
    $verifier->expects('verify')->andReturnTrue();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('delete')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'delete';
    });
    $logger = mock(LoggerInterface::class);
    $logger->expects('error')->with('[OAUTH][CODE-REUSE]', ['grant_id' => 'grant'])->andReturnUsing(static function () use (&$order): void {
        $order[] = 'log';
    });
    $handler = new ExchangeAuthorizationCodeCommandHandler($codes, $clients, $grants, mock(OAuthTokenRepositoryInterface::class), $verifier, mock(TokenPairIssuer::class), mock(OAuthUserEligibility::class), mock(OAuthServerConfig::class), mock(ClockInterface::class), $generator, $logger);

    expect(fn () => $handler->handle(new ExchangeAuthorizationCodeCommand('raw', 'client', 'https://app.example/callback', 'valid')))->toThrow(OAuthErrorException::class);
    expect($order)->toBe(['delete', 'commit', 'log']);
});

it('deletes old tokens before issuing a pair with the code scopes and authorizes the client', function (): void {
    $now = new DateTimeImmutable();
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode());
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $verifier = mock(PkceVerifier::class);
    $verifier->expects('verify')->andReturnTrue();
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $order = [];
    $grants->expects('upsert')->with('user', 'client', [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'http://localhost/mcp')->andReturnUsing(static function () use (&$order, $now): OAuthGrantDTO {
        $order[] = 'upsert';

        return new OAuthGrantDTO('grant', 'user', 'client', 'Client', [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'http://localhost/mcp', $now);
    });
    $tokens = mock(OAuthTokenRepositoryInterface::class);
    $tokens->expects('deleteTokensForGrant')->with('grant')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'deleteTokensForGrant';
    });
    $issuer = mock(TokenPairIssuer::class);
    $issuer->expects('issue')->with('grant', [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite])->andReturnUsing(static function () use (&$order): OAuthTokenPairDTO {
        $order[] = 'issue';

        return new OAuthTokenPairDTO('at', 'rt', 900, [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite]);
    });
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->with('user')->andReturnTrue();
    $config = mock(OAuthServerConfig::class);
    $config->expects('isCanonicalResource')->never();
    $codes->expects('markUsed')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'markUsed';
    });
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn($now);

    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');
    $codes->expects('commit')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'commit';
    });
    $pair = (new ExchangeAuthorizationCodeCommandHandler($codes, $clients, $grants, $tokens, $verifier, $issuer, $eligibility, $config, $clock, $generator, mock(LoggerInterface::class)))->handle(new ExchangeAuthorizationCodeCommand('raw', 'client', 'https://app.example/callback', 'valid'));

    expect($pair->accessToken)->toBe('at')->and($order)->toBe(['upsert', 'deleteTokensForGrant', 'issue', 'markUsed', 'commit']);
});

it('does not revoke a spent code presented by another client', function (): void {
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode(true));
    $codes->expects('rollback');
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('delete')->never();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');

    expect(fn () => (new ExchangeAuthorizationCodeCommandHandler($codes, $clients, $grants, mock(OAuthTokenRepositoryInterface::class), mock(PkceVerifier::class), mock(TokenPairIssuer::class), mock(OAuthUserEligibility::class), mock(OAuthServerConfig::class), mock(ClockInterface::class), $generator, mock(LoggerInterface::class)))->handle(new ExchangeAuthorizationCodeCommand('raw', 'other-client', 'https://app.example/callback', 'valid')))
        ->toThrow(OAuthErrorException::class);
});

it('revokes all grants and commits when the user is ineligible', function (): void {
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode());
    $order = [];
    $codes->expects('commit')->andReturnUsing(static function () use (&$order): void {
        $order[] = 'commit';
    });
    $codes->expects('rollback')->never();
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('deleteAllForUser')->with('user')->andReturnUsing(static function () use (&$order): int {
        $order[] = 'deleteAll';

        return 1;
    });
    $verifier = mock(PkceVerifier::class);
    $verifier->expects('verify')->andReturnTrue();
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andReturn(new DateTimeImmutable());
    $eligibility = mock(OAuthUserEligibility::class);
    $eligibility->expects('isEligible')->with('user')->andReturnFalse();
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->andReturn('hash');

    expect(fn () => (new ExchangeAuthorizationCodeCommandHandler($codes, $clients, $grants, mock(OAuthTokenRepositoryInterface::class), $verifier, mock(TokenPairIssuer::class), $eligibility, mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new ExchangeAuthorizationCodeCommand('raw', 'client', 'https://app.example/callback', 'valid')))
        ->toThrow(OAuthErrorException::class, 'User is not eligible.');
    expect($order)->toBe(['deleteAll', 'commit']);
});

it('rethrows the original exchange failure when rollback also fails', function (): void {
    $original = new RuntimeException('clock failed');
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode());
    $codes->expects('rollback')->andThrow(new LogicException('rollback failed'));
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $verifier = mock(PkceVerifier::class);
    $verifier->expects('verify')->andReturnTrue();
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andThrow($original);
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');

    expect(fn () => (new ExchangeAuthorizationCodeCommandHandler($codes, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthTokenRepositoryInterface::class), $verifier, mock(TokenPairIssuer::class), mock(OAuthUserEligibility::class), mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new ExchangeAuthorizationCodeCommand('raw', 'client', 'https://app.example/callback', 'valid')))
        ->toThrow(RuntimeException::class, 'clock failed');
});

it('rolls back and rethrows the original exchange failure', function (): void {
    $original = new RuntimeException('clock failed');
    $codes = mock(OAuthAuthorizationCodeRepositoryInterface::class);
    $codes->expects('beginTransaction');
    $codes->expects('findByHashForUpdate')->andReturn(exchangeCode());
    $codes->expects('rollback')->once();
    $clients = mock(OAuthClientRepositoryInterface::class);
    $clients->expects('findByClientId')->andReturn(exchangeClient());
    $verifier = mock(PkceVerifier::class);
    $verifier->expects('verify')->andReturnTrue();
    $clock = mock(ClockInterface::class);
    $clock->expects('now')->andThrow($original);
    $generator = mock(OAuthTokenGenerator::class);
    $generator->expects('hash')->with('raw')->andReturn('hash');

    expect(fn () => (new ExchangeAuthorizationCodeCommandHandler($codes, $clients, mock(OAuthGrantRepositoryInterface::class), mock(OAuthTokenRepositoryInterface::class), $verifier, mock(TokenPairIssuer::class), mock(OAuthUserEligibility::class), mock(OAuthServerConfig::class), $clock, $generator, mock(LoggerInterface::class)))->handle(new ExchangeAuthorizationCodeCommand('raw', 'client', 'https://app.example/callback', 'valid')))
        ->toThrow(RuntimeException::class, 'clock failed');
});
