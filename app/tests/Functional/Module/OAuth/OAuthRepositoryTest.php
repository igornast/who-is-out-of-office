<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\DTO\OAuth\OAuthClientDTO;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Entity\OAuthGrant;
use Doctrine\ORM\TransactionRequiredException;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\Exception\InvalidUuidStringException;

beforeEach(function (): void {
    self::bootKernel();
    $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    $connection = $this->entityManager->getConnection();
    $connection->executeStatement('DELETE FROM oauth_refresh_token');
    $connection->executeStatement('DELETE FROM oauth_access_token');
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
    $this->clientRepository = self::getContainer()->get(OAuthClientRepositoryInterface::class);
    $this->grantRepository = self::getContainer()->get(OAuthGrantRepositoryInterface::class);
    $this->codeRepository = self::getContainer()->get(OAuthAuthorizationCodeRepositoryInterface::class);
    $this->tokenRepository = self::getContainer()->get(OAuthTokenRepositoryInterface::class);
    $this->userId = (string) $this->entityManager->getConnection()->fetchOne(
        'SELECT id FROM user WHERE email = :email',
        ['email' => 'admin@whoisooo.app'],
    );
    $this->otherUserId = (string) $this->entityManager->getConnection()->fetchOne(
        'SELECT id FROM user WHERE email = :email',
        ['email' => 'user@whoisooo.app'],
    );
    $this->createOAuthClient = static function (
        OAuthClientRepositoryInterface $repository,
        string $clientId,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $lastConsentedAt = null,
    ): OAuthClientDTO {
        $clientId .= '-'.bin2hex(random_bytes(4));
        $at = $lastConsentedAt ?? $createdAt ?? new DateTimeImmutable();
        $repository->recordConsent($clientId, sprintf('Client %s', $clientId), $at);

        return $repository->findByClientId($clientId);
    };
});

afterEach(function (): void {
    $connection = $this->entityManager->getConnection();
    $connection->executeStatement('DELETE FROM oauth_refresh_token');
    $connection->executeStatement('DELETE FROM oauth_access_token');
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
    $connection->executeStatement("DELETE FROM user WHERE email LIKE 'oauth-cascade-%@example.com'");
});

it('records consent once and updates the name and consent timestamp without changing creation', function (): void {
    $at = new DateTimeImmutable('2026-01-01 10:00:00');
    $this->clientRepository->recordConsent('consent-client', 'First name', $at);
    $first = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM oauth_client WHERE client_id = :clientId', ['clientId' => 'consent-client']);
    $later = $at->modify('+1 hour');
    $this->clientRepository->recordConsent('consent-client', 'Latest name', $later);
    $second = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM oauth_client WHERE client_id = :clientId', ['clientId' => 'consent-client']);

    expect($second['client_name'])->toBe('Latest name')
        ->and($second['last_consented_at'])->toBe($later->format('Y-m-d H:i:s'))
        ->and($second['created_at'])->toBe($first['created_at'])
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_client WHERE client_id = :clientId', ['clientId' => 'consent-client']))->toBe(1);
});

it('stores 255-character and case-variant client ids byte exactly', function (): void {
    $long = str_repeat('x', 255);
    $at = new DateTimeImmutable();
    $this->clientRepository->recordConsent($long, 'Long', $at);
    $this->clientRepository->recordConsent('Case-Client', 'Upper', $at);
    $this->clientRepository->recordConsent('case-client', 'Lower', $at);

    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_client'))->toBe(3)
        ->and($this->clientRepository->findByClientId('CASE-CLIENT'))->toBeNull()
        ->and($this->clientRepository->findByClientId('Case-Client')->clientName)->toBe('Upper');
});

it('stores an authorization code against the exact client row', function (): void {
    $this->clientRepository->recordConsent('Case-Client', 'Upper', new DateTimeImmutable());
    $this->clientRepository->recordConsent('case-client', 'Lower', new DateTimeImmutable());
    $this->codeRepository->save('exact-code', $this->userId, 'case-client', 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));

    $fk = $this->entityManager->getConnection()->fetchOne('SELECT oauth_client_id FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'exact-code']);
    $expected = $this->entityManager->getConnection()->fetchOne('SELECT id FROM oauth_client WHERE client_id = :clientId', ['clientId' => 'case-client']);

    expect($fk)->toBe($expected);
});

it('upserts one grant per user and client and replaces its scopes', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'upsert-client');

    $first = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $second = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'http://localhost/mcp');

    expect($second->id)->toBe($first->id)
        ->and($second->scopes)->toBe([OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite])
        ->and($this->grantRepository->findForUser($this->userId))->toHaveCount(1);
});

it('cascades access and refresh tokens when a grant is deleted', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'cascade-client');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveAccessToken($grant->id, 'access-hash', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'refresh-hash', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE oauth_grant_id = :id', ['id' => $grant->id]))->toBe(1)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE oauth_grant_id = :id', ['id' => $grant->id]))->toBe(1);

    $this->grantRepository->delete($grant->id);

    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE oauth_grant_id = :id', ['id' => $grant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE oauth_grant_id = :id', ['id' => $grant->id]))->toBe(0);
});

it('finds an access token by hash with user email and the token\'s own scopes', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'access-client');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'http://localhost/mcp');
    $this->tokenRepository->saveAccessToken($grant->id, 'access-hash-own-scopes', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));

    $token = $this->tokenRepository->findAccessTokenByHash('access-hash-own-scopes');

    expect($token)->not->toBeNull()
        ->and($token->userId)->toBe($this->userId)
        ->and($token->userEmail)->toBe('admin@whoisooo.app')
        ->and($token->clientId)->toBe($client->clientId)
        ->and($token->scopes)->toBe([OAuthScopeEnum::LeaveRead]);
});

it('updates last_used_at at most every five minutes', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'touch-client');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $firstAt = new DateTimeImmutable('2026-01-01 10:00:00');
    $this->grantRepository->touchLastUsed($grant->id, $firstAt);
    $this->grantRepository->touchLastUsed($grant->id, $firstAt->modify('+4 minutes'));
    $afterFourMinutes = $this->entityManager->getConnection()->fetchOne(
        'SELECT last_used_at FROM oauth_grant WHERE id = :id',
        ['id' => $grant->id],
    );
    $this->grantRepository->touchLastUsed($grant->id, $firstAt->modify('+6 minutes'));
    $afterSixMinutes = $this->entityManager->getConnection()->fetchOne(
        'SELECT last_used_at FROM oauth_grant WHERE id = :id',
        ['id' => $grant->id],
    );

    expect($afterFourMinutes)->toBe($firstAt->format('Y-m-d H:i:s'))
        ->and($afterSixMinutes)->toBe($firstAt->modify('+6 minutes')->format('Y-m-d H:i:s'));
});

it('deletes clients without grants whose consent is older than the cutoff', function (): void {
    $cutoff = new DateTimeImmutable('2026-01-02 00:00:00');
    $oldNever = ($this->createOAuthClient)($this->clientRepository, 'old-never', $cutoff->modify('-1 day'));
    $oldWithGrant = ($this->createOAuthClient)($this->clientRepository, 'old-with-grant', $cutoff->modify('-1 day'));
    $recentNever = ($this->createOAuthClient)($this->clientRepository, 'recent-never', $cutoff->modify('+1 day'));

    $this->grantRepository->upsert($this->userId, $oldWithGrant->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');

    expect($this->clientRepository->deleteWithoutGrantsConsentedBefore($cutoff))->toBe(1)
        ->and($this->clientRepository->findByClientId($oldNever->clientId))->toBeNull()
        ->and($this->clientRepository->findByClientId($oldWithGrant->clientId))->not->toBeNull()
        ->and($this->clientRepository->findByClientId($recentNever->clientId))->not->toBeNull();
});

it('deletes grants that have no live access or refresh token', function (): void {
    $expiredClient = ($this->createOAuthClient)($this->clientRepository, 'expired-grant');
    $liveClient = ($this->createOAuthClient)($this->clientRepository, 'live-grant');
    $expiredGrant = $this->grantRepository->upsert($this->userId, $expiredClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $liveGrant = $this->grantRepository->upsert($this->userId, $liveClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $now = new DateTimeImmutable('2026-01-01 00:00:00');
    $this->tokenRepository->saveAccessToken($expiredGrant->id, 'expired-access', [OAuthScopeEnum::LeaveRead], $now->modify('-1 minute'));
    $this->tokenRepository->saveRefreshToken($liveGrant->id, 'live-refresh', [OAuthScopeEnum::LeaveRead], $now->modify('+1 day'));

    expect($this->grantRepository->deleteWithoutLiveTokens($now))->toBe(1);
    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $expiredGrant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $liveGrant->id]))->toBe(1);
});

it('deletes all grants of one user and nothing of another', function (): void {
    $firstClient = ($this->createOAuthClient)($this->clientRepository, 'delete-user-one');
    $secondClient = ($this->createOAuthClient)($this->clientRepository, 'delete-user-two');
    $firstGrant = $this->grantRepository->upsert($this->userId, $firstClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $secondGrant = $this->grantRepository->upsert($this->otherUserId, $secondClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');

    expect($this->grantRepository->deleteAllForUser($this->userId))->toBe(1);
    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $firstGrant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $secondGrant->id]))->toBe(1);
});

it('writes created_at and updated_at on every new row', function (): void {
    $createdAt = new DateTimeImmutable('2026-01-01 10:00:00');
    $client = ($this->createOAuthClient)($this->clientRepository, 'timestamps-client', $createdAt);
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->codeRepository->save('timestamps-code', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $this->tokenRepository->saveAccessToken($grant->id, 'timestamps-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'timestamps-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    $counts = $this->entityManager->getConnection()->fetchAssociative(<<<'SQL'
        SELECT
            (SELECT COUNT(*) FROM oauth_client WHERE client_id = :clientId AND created_at IS NOT NULL AND updated_at IS NOT NULL) AS clients,
            (SELECT COUNT(*) FROM oauth_grant WHERE id = :grantId AND created_at IS NOT NULL AND updated_at IS NOT NULL) AS grants,
            (SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :codeHash AND created_at IS NOT NULL AND updated_at IS NOT NULL) AS codes,
            (SELECT COUNT(*) FROM oauth_access_token at WHERE token_hash = :accessHash AND created_at IS NOT NULL AND updated_at IS NOT NULL) AS access_tokens,
            (SELECT COUNT(*) FROM oauth_refresh_token rt WHERE token_hash = :refreshHash AND created_at IS NOT NULL AND updated_at IS NOT NULL) AS refresh_tokens
    SQL, [
        'clientId' => $client->clientId,
        'grantId' => $grant->id,
        'codeHash' => 'timestamps-code',
        'accessHash' => 'timestamps-access',
        'refreshHash' => 'timestamps-refresh',
    ]);

    expect(array_map('intval', $counts))->toBe([
        'clients' => 1,
        'grants' => 1,
        'codes' => 1,
        'access_tokens' => 1,
        'refresh_tokens' => 1,
    ]);

    $timestamps = $this->entityManager->getConnection()->fetchAssociative(<<<'SQL'
        SELECT
            (SELECT created_at FROM oauth_client WHERE client_id = :clientId) AS client_created,
            (SELECT updated_at FROM oauth_client WHERE client_id = :clientId) AS client_updated,
            (SELECT updated_at FROM oauth_grant WHERE id = :grantId) AS grant_updated,
            (SELECT updated_at FROM oauth_authorization_code WHERE code_hash = :codeHash) AS code_updated,
            (SELECT updated_at FROM oauth_access_token WHERE token_hash = :accessHash) AS access_updated,
            (SELECT updated_at FROM oauth_refresh_token WHERE token_hash = :refreshHash) AS refresh_updated
    SQL, [
        'clientId' => $client->clientId,
        'grantId' => $grant->id,
        'codeHash' => 'timestamps-code',
        'accessHash' => 'timestamps-access',
        'refreshHash' => 'timestamps-refresh',
    ]);

    expect($timestamps['client_created'])->toBe($createdAt->format('Y-m-d H:i:s'))
        ->and($timestamps['client_updated'])->not->toBeNull()
        ->and($timestamps['grant_updated'])->not->toBeNull()
        ->and($timestamps['code_updated'])->not->toBeNull()
        ->and($timestamps['access_updated'])->not->toBeNull()
        ->and($timestamps['refresh_updated'])->not->toBeNull();
});

it('keeps authorization codes and clears their grant when the grant is deleted', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'grant-code-delete');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->codeRepository->save('grant-code-delete-hash', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $codeId = (string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'grant-code-delete-hash']);
    $this->codeRepository->markUsed($codeId, $grant->id, new DateTimeImmutable());

    $this->grantRepository->delete($grant->id);

    expect($this->entityManager->getConnection()->fetchAssociative('SELECT oauth_grant_id FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'grant-code-delete-hash']))->toBe(['oauth_grant_id' => null]);
});

it('cascades grants codes and tokens when a client is deleted', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'client-cascade');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->codeRepository->save('client-cascade-code', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $this->tokenRepository->saveAccessToken($grant->id, 'client-cascade-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'client-cascade-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    $this->entityManager->getConnection()->beginTransaction();
    $this->entityManager->getConnection()->executeStatement('DELETE FROM oauth_client WHERE id = :id', ['id' => $client->id]);

    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $grant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'client-cascade-code']))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE token_hash = :hash', ['hash' => 'client-cascade-access']))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'client-cascade-refresh']))->toBe(0);

    $this->entityManager->getConnection()->rollBack();
});

it('cascades grants codes and tokens when a user is deleted', function (): void {
    $this->entityManager->beginTransaction();
    $client = ($this->createOAuthClient)($this->clientRepository, 'user-cascade');
    $user = new User(Uuid::uuid4(), 'Cascade', 'User', sprintf('oauth-cascade-%s@example.com', bin2hex(random_bytes(4))), 'password');
    $this->entityManager->persist($user);
    $this->entityManager->flush();
    $cascadeUserId = $user->id->toString();
    $grant = $this->grantRepository->upsert($cascadeUserId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->codeRepository->save('user-cascade-code', $cascadeUserId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $this->tokenRepository->saveAccessToken($grant->id, 'user-cascade-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'user-cascade-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    $this->entityManager->getConnection()->executeStatement('DELETE FROM user WHERE id = :id', ['id' => $cascadeUserId]);

    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE id = :id', ['id' => $grant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'user-cascade-code']))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE token_hash = :hash', ['hash' => 'user-cascade-access']))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'user-cascade-refresh']))->toBe(0);

    $this->entityManager->getConnection()->rollBack();
});

it('deletes only the access and refresh tokens belonging to a grant', function (): void {
    $firstClient = ($this->createOAuthClient)($this->clientRepository, 'delete-tokens-first');
    $secondClient = ($this->createOAuthClient)($this->clientRepository, 'delete-tokens-second');
    $firstGrant = $this->grantRepository->upsert($this->userId, $firstClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $secondGrant = $this->grantRepository->upsert($this->userId, $secondClient->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveAccessToken($firstGrant->id, 'delete-tokens-first-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($firstGrant->id, 'delete-tokens-first-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));
    $this->tokenRepository->saveAccessToken($secondGrant->id, 'delete-tokens-second-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($secondGrant->id, 'delete-tokens-second-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    $this->tokenRepository->deleteTokensForGrant($firstGrant->id);

    expect($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE oauth_grant_id = :id', ['id' => $firstGrant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE oauth_grant_id = :id', ['id' => $firstGrant->id]))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE oauth_grant_id = :id', ['id' => $secondGrant->id]))->toBe(1)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE oauth_grant_id = :id', ['id' => $secondGrant->id]))->toBe(1);
});

it('finds the grant for access and refresh token hashes', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'grant-by-token');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveAccessToken($grant->id, 'grant-by-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'grant-by-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    expect($this->tokenRepository->findGrantIdByTokenHash('grant-by-access'))->toBe($grant->id)
        ->and($this->tokenRepository->findGrantIdByTokenHash('grant-by-refresh'))->toBe($grant->id)
        ->and($this->tokenRepository->findGrantIdByTokenHash('grant-by-unknown'))->toBeNull();
});

it('marks a code used and deletes unused codes for one user and client', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'code-cleanup');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->codeRepository->save('code-used', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $this->codeRepository->save('code-unused', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $this->codeRepository->save('code-other-user', $this->otherUserId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));

    $usedAt = new DateTimeImmutable('2026-01-01 10:00:00');
    $usedCodeId = (string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'code-used']);
    $this->codeRepository->markUsed($usedCodeId, $grant->id, $usedAt);

    expect($this->codeRepository->deleteUnusedForUserAndClient($this->userId, $client->clientId))->toBe(1)
        ->and($this->entityManager->getConnection()->fetchAssociative('SELECT used_at, oauth_grant_id FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'code-used']))->toMatchArray(['used_at' => $usedAt->format('Y-m-d H:i:s'), 'oauth_grant_id' => $grant->id])
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'code-unused']))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'code-other-user']))->toBe(1);
});

it('rejects malformed OAuth UUID identifiers', function (): void {
    expect(fn (): mixed => $this->grantRepository->findById('not-a-uuid'))->toThrow(InvalidUuidStringException::class);
});

it('locks authorization codes in a transaction and returns null for an unknown hash', function (): void {
    $this->codeRepository->beginTransaction();
    expect($this->codeRepository->findByHashForUpdate('missing-code'))->toBeNull();
    $this->codeRepository->commit();
});

it('locks an existing authorization code in a transaction', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'code-lock');
    $this->codeRepository->save('code-lock-hash', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $this->codeRepository->beginTransaction();
    $code = $this->codeRepository->findByHashForUpdate('code-lock-hash');
    $this->codeRepository->commit();

    expect($code)->not->toBeNull()->and($code->id)->not->toBeEmpty();
});

it('throws when locking an authorization code outside a transaction', function (): void {
    expect(fn (): mixed => $this->codeRepository->findByHashForUpdate('missing-code'))->toThrow(TransactionRequiredException::class);
});

it('locks refresh tokens in a transaction and returns null for an unknown hash', function (): void {
    $this->tokenRepository->beginTransaction();
    expect($this->tokenRepository->findRefreshTokenByHashForUpdate('missing-refresh'))->toBeNull();
    $this->tokenRepository->commit();
});

it('locks an existing refresh token in a transaction', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'refresh-lock');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveRefreshToken($grant->id, 'refresh-lock-hash', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));
    $this->tokenRepository->beginTransaction();
    $token = $this->tokenRepository->findRefreshTokenByHashForUpdate('refresh-lock-hash');
    $this->tokenRepository->commit();

    expect($token)->not->toBeNull()->and($token->grantId)->toBe($grant->id);
});

it('throws when locking a refresh token outside a transaction', function (): void {
    expect(fn (): mixed => $this->tokenRepository->findRefreshTokenByHashForUpdate('missing-refresh'))->toThrow(TransactionRequiredException::class);
});

it('keeps managed users attached after OAuth bulk mutations', function (): void {
    $user = $this->entityManager->getRepository(User::class)->find(Uuid::fromString($this->userId));
    $client = ($this->createOAuthClient)($this->clientRepository, 'managed-user');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveAccessToken($grant->id, 'managed-user-access', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+15 minutes'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'managed-user-refresh', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));

    $this->grantRepository->touchLastUsed($grant->id, new DateTimeImmutable());
    $this->clientRepository->recordConsent($client->clientId, $client->clientName, new DateTimeImmutable());
    $this->clientRepository->deleteWithoutGrantsConsentedBefore(new DateTimeImmutable('+1 day'));
    $this->grantRepository->delete($grant->id);
    $this->grantRepository->deleteAllForUser($this->otherUserId);
    $this->grantRepository->deleteWithoutLiveTokens(new DateTimeImmutable());
    $this->codeRepository->deleteUnusedForUserAndClient($this->userId, $client->clientId);
    $this->codeRepository->deleteExpiredOrUsedBefore(new DateTimeImmutable());
    $this->tokenRepository->deleteTokensForGrant($grant->id);
    $this->tokenRepository->deleteExpired(new DateTimeImmutable());

    expect($this->entityManager->contains($user))->toBeTrue();
});

it('rejects unknown scopes loaded from storage', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'unknown-scope');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->entityManager->getConnection()->executeStatement('UPDATE oauth_grant SET scopes = :scopes WHERE id = :id', ['scopes' => '["unknown"]', 'id' => $grant->id]);
    $managedGrant = $this->entityManager->getRepository(OAuthGrant::class)->find(Uuid::fromString($grant->id));
    if ($managedGrant instanceof OAuthGrant) {
        $this->entityManager->detach($managedGrant);
    }

    expect(fn (): mixed => $this->grantRepository->findById($grant->id))->toThrow(ValueError::class);
});

it('deletes expired access tokens immediately but refresh tokens only after one day', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'expiry-cutoffs');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $now = new DateTimeImmutable('2026-01-02 00:00:00');
    $this->tokenRepository->saveAccessToken($grant->id, 'expired-access-cutoff', [OAuthScopeEnum::LeaveRead], $now->modify('-1 second'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'refresh-12-hours-old', [OAuthScopeEnum::LeaveRead], $now->modify('-12 hours'));
    $this->tokenRepository->saveRefreshToken($grant->id, 'refresh-more-than-day-old', [OAuthScopeEnum::LeaveRead], $now->modify('-1 day -1 second'));

    expect($this->tokenRepository->deleteExpired($now))->toBe(2)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE token_hash = :hash', ['hash' => 'expired-access-cutoff']))->toBe(0)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'refresh-12-hours-old']))->toBe(1)
        ->and($this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'refresh-more-than-day-old']))->toBe(0);
});

it('finds and rotates a refresh token', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'rotate-refresh');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveRefreshToken($grant->id, 'rotate-refresh-hash', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));
    $this->entityManager->clear();
    $id = (string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'rotate-refresh-hash']);
    $rotatedAt = new DateTimeImmutable('2026-01-02 00:00:00');

    $this->tokenRepository->markRefreshTokenRotated($id, $rotatedAt);

    expect($this->entityManager->getConnection()->fetchOne('SELECT rotated_at FROM oauth_refresh_token WHERE id = :id', ['id' => $id]))->toBe($rotatedAt->format('Y-m-d H:i:s'));
});

it('refreshes a managed authorization code before returning it from a locked finder', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'code-refresh');
    $this->codeRepository->save('code-refresh-hash', $this->userId, $client->clientId, 'http://localhost/callback', 'challenge', [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp', new DateTimeImmutable('+1 minute'));
    $codeId = (string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM oauth_authorization_code WHERE code_hash = :hash', ['hash' => 'code-refresh-hash']);

    $this->entityManager->beginTransaction();
    $this->codeRepository->findByHashForUpdate('code-refresh-hash');
    $usedAt = new DateTimeImmutable('2026-01-02 00:00:00');
    $this->entityManager->getConnection()->executeStatement(
        'UPDATE oauth_authorization_code SET used_at = :usedAt WHERE id = :id',
        ['usedAt' => $usedAt->format('Y-m-d H:i:s'), 'id' => $codeId],
    );
    $refreshedCode = $this->codeRepository->findByHashForUpdate('code-refresh-hash');
    $this->entityManager->rollback();

    expect($refreshedCode)->not->toBeNull()->and($refreshedCode->usedAt)->not->toBeNull();
});

it('refreshes a managed refresh token before returning it from a locked finder', function (): void {
    $client = ($this->createOAuthClient)($this->clientRepository, 'token-refresh');
    $grant = $this->grantRepository->upsert($this->userId, $client->clientId, [OAuthScopeEnum::LeaveRead], 'http://localhost/mcp');
    $this->tokenRepository->saveRefreshToken($grant->id, 'token-refresh-hash', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+30 days'));
    $tokenId = (string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM oauth_refresh_token WHERE token_hash = :hash', ['hash' => 'token-refresh-hash']);

    $this->entityManager->beginTransaction();
    $this->tokenRepository->findRefreshTokenByHashForUpdate('token-refresh-hash');
    $rotatedAt = new DateTimeImmutable('2026-01-02 00:00:00');
    $this->entityManager->getConnection()->executeStatement(
        'UPDATE oauth_refresh_token SET rotated_at = :rotatedAt WHERE id = :id',
        ['rotatedAt' => $rotatedAt->format('Y-m-d H:i:s'), 'id' => $tokenId],
    );
    $refreshedToken = $this->tokenRepository->findRefreshTokenByHashForUpdate('token-refresh-hash');
    $this->entityManager->rollback();

    expect($refreshedToken)->not->toBeNull()->and($refreshedToken->rotatedAt)->not->toBeNull();
});
