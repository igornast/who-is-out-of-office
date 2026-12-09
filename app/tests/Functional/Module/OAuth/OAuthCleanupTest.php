<?php

declare(strict_types=1);

use App\Module\OAuth\Command\OAuthCleanupCommand;
use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthClientDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function (): void {
    self::bootKernel();
    $this->connection = self::getContainer()->get(Connection::class);
    $this->cleanupOAuthTables = function (): void {
        $this->connection->executeStatement('DELETE FROM oauth_refresh_token');
        $this->connection->executeStatement('DELETE FROM oauth_access_token');
        $this->connection->executeStatement('DELETE FROM oauth_authorization_code');
        $this->connection->executeStatement('DELETE FROM oauth_grant');
        $this->connection->executeStatement('DELETE FROM oauth_client');
    };
    ($this->cleanupOAuthTables)();
    $this->clientRepository = self::getContainer()->get(OAuthClientRepositoryInterface::class);
    $this->codeRepository = self::getContainer()->get(OAuthAuthorizationCodeRepositoryInterface::class);
    $this->grantRepository = self::getContainer()->get(OAuthGrantRepositoryInterface::class);
    $this->tokenRepository = self::getContainer()->get(OAuthTokenRepositoryInterface::class);
    $this->userId = (string) $this->connection->fetchOne('SELECT id FROM user WHERE email = :email', ['email' => 'admin@whoisooo.app']);
});

afterEach(function (): void {
    ($this->cleanupOAuthTables)();
});

function saveCleanupClient(OAuthClientRepositoryInterface $repository, string $clientId, DateTimeImmutable $consentedAt): OAuthClientDTO
{
    $repository->recordConsent($clientId, $clientId, $consentedAt);

    return $repository->findByClientId($clientId);
}

it('deletes expired codes, expired tokens, dead grants and never-authorized old clients but keeps live ones', function (): void {
    $now = new DateTimeImmutable();
    $old = $now->modify('-2 days');
    $clientRepository = $this->clientRepository;
    $oldClient = saveCleanupClient($clientRepository, 'cleanup-old-never', $old);
    $recentClient = saveCleanupClient($clientRepository, 'cleanup-recent-never', $now->modify('-1 hour'));
    $deadClient = saveCleanupClient($clientRepository, 'cleanup-dead-grant', $old);
    $liveClient = saveCleanupClient($clientRepository, 'cleanup-live-grant', $old);

    $deadGrant = $this->grantRepository->upsert($this->userId, $deadClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $liveGrant = $this->grantRepository->upsert($this->userId, $liveClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveAccessToken($deadGrant->id, 'cleanup-dead-access', [OAuthScopeEnum::LeaveRead], $now->modify('-1 minute'));
    $this->tokenRepository->saveRefreshToken($deadGrant->id, 'cleanup-dead-refresh', [OAuthScopeEnum::LeaveRead], $now->modify('-2 days'));
    $this->tokenRepository->saveAccessToken($liveGrant->id, 'cleanup-live-access', [OAuthScopeEnum::LeaveRead], $now->modify('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($liveGrant->id, 'cleanup-live-refresh', [OAuthScopeEnum::LeaveRead], $now->modify('+30 days'));
    $this->codeRepository->save('cleanup-expired-code', $this->userId, $liveClient->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', $now->modify('-1 minute'));
    $this->codeRepository->save('cleanup-live-code', $this->userId, $liveClient->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', $now->modify('+1 minute'));

    expect((self::getContainer()->get(OAuthCleanupCommand::class))())->toBe(0);

    expect($this->clientRepository->findByClientId($oldClient->clientId))->toBeNull()
        ->and($this->clientRepository->findByClientId($recentClient->clientId))->not->toBeNull()
        ->and($this->connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $deadGrant->id]))->toBe(0)
        ->and($this->connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $liveGrant->id]))->toBe(1)
        ->and($this->connection->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE token_hash = :hash', ['hash' => 'cleanup-dead-access']))->toBe(0)
        ->and($this->connection->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'cleanup-dead-refresh']))->toBe(0)
        ->and($this->connection->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'cleanup-expired-code']))->toBe(0)
        ->and($this->connection->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'cleanup-live-code']))->toBe(1);
});

it('keeps a client without grants consented within the day', function (): void {
    $now = new DateTimeImmutable();
    $client = saveCleanupClient($this->clientRepository, 'cleanup-authorized-without-grant', $now->modify('-2 days'));
    $this->clientRepository->recordConsent($client->clientId, $client->clientName, $now);

    (self::getContainer()->get(OAuthCleanupCommand::class))();

    expect($this->clientRepository->findByClientId($client->clientId))->not->toBeNull();
});

it('keeps a client at the cleanup cutoff and deletes one just past it', function (): void {
    $now = new DateTimeImmutable('2026-01-02 03:15:00');
    self::getContainer()->set(ClockInterface::class, new MockClock($now));
    $cutoff = $now->modify('-24 hours');
    $atCutoff = saveCleanupClient($this->clientRepository, 'cleanup-at-cutoff', $cutoff);
    $pastCutoff = saveCleanupClient($this->clientRepository, 'cleanup-past-cutoff', $cutoff->modify('-1 second'));

    (self::getContainer()->get(OAuthCleanupCommand::class))();

    expect($this->clientRepository->findByClientId($atCutoff->clientId))->not->toBeNull()
        ->and($this->clientRepository->findByClientId($pastCutoff->clientId))->toBeNull();
});
