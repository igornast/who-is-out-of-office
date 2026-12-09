<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Shared\Facade\OAuthFacadeInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

const TOKEN_ENDPOINT_TEST_USER = 'admin@whoisooo.app';

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    $connection = self::getContainer()->get(Connection::class);
    $connection->executeStatement('DELETE FROM oauth_access_token');
    $connection->executeStatement('DELETE FROM oauth_refresh_token');
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
    $userId = $connection->fetchOne('SELECT id FROM user WHERE email = ?', [TOKEN_ENDPOINT_TEST_USER]);
    self::getContainer()->get('limiter.oauth_authorize_decision')->create((string) $userId)->reset();
    $this->oauthClient = (object) ['clientId' => 'whoisooo-test-client', 'clientName' => 'Test MCP client'];
});

afterEach(function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $connection->executeStatement('DELETE FROM oauth_access_token');
    $connection->executeStatement('DELETE FROM oauth_refresh_token');
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
});

function tokenEndpointCode(KernelBrowser $client, object $oauthClient, string $verifier, string $scope = 'leave:read leave:write'): string
{
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    loginWithBrowserKitForm($client, TOKEN_ENDPOINT_TEST_USER, '123');
    $query = [
        'response_type' => 'code',
        'client_id' => $oauthClient->clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'scope' => $scope,
        'resource' => 'https://whoisooo.test/mcp',
        'state' => 'token-state',
    ];
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($query));
    $client->submit($crawler->selectButton('Allow')->form(), [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);
    $location = $client->getResponse()->headers->get('Location');
    if (!is_string($location)) {
        throw new RuntimeException(sprintf('Authorization failed (%d): %s', $client->getResponse()->getStatusCode(), $client->getResponse()->getContent()));
    }
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    return (string) $params['code'];
}

it('exchanges an authorization code for opaque fifteen-minute tokens and stores only hashes', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'client_id' => $this->oauthClient->clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code_verifier' => $verifier,
    ], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('no-store')
        ->and($client->getResponse()->headers->get('Pragma'))->toContain('no-cache')
        ->and($payload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR))->toHaveKeys(['access_token', 'refresh_token', 'token_type', 'expires_in', 'scope', 'iss'])
        ->and($payload['access_token'])->toStartWith('ooo_at_')
        ->and($payload['refresh_token'])->toStartWith('ooo_rt_')
        ->and($payload['expires_in'])->toBe(900)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE token_hash = ?', [hash('sha256', $payload['access_token'])]))->toBe(1)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_access_token WHERE token_hash = ?', [$payload['access_token']]))->toBe(0)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = ?', [hash('sha256', $payload['refresh_token'])]))->toBe(1)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_refresh_token WHERE token_hash = ?', [$payload['refresh_token']]))->toBe(0)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = ?', [hash('sha256', $code)]))->toBe(1)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code WHERE code_hash = ?', [$code]))->toBe(0);
});

it('rejects invalid verifier, redirect and unknown clients without issuing tokens', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'client_id' => $this->oauthClient->clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code_verifier' => 'wrongwrongwrongwrongwrongwrongwrongwrongwrongwrongwrong',
    ], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant');

    $client->request('POST', '/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => 'unknown-client',
        'code' => $code,
        'redirect_uri' => 'https://client.example/callback',
        'code_verifier' => $verifier,
    ], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_client');
});

it('refuses to exchange a code for a case variant of its client id', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'client_id' => 'WHOISOOO-TEST-CLIENT',
        'redirect_uri' => 'https://client.example/callback',
        'code_verifier' => $verifier,
    ], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_client')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT used_at FROM oauth_authorization_code WHERE code_hash = ?', [hash('sha256', $code)]))->toBeNull()
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);
});

it('keeps grants of case-variant client ids separate', function (): void {
    $facade = self::getContainer()->get(OAuthFacadeInterface::class);
    $repository = self::getContainer()->get(OAuthClientRepositoryInterface::class);
    $connection = self::getContainer()->get(Connection::class);
    $userId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', [TOKEN_ENDPOINT_TEST_USER]);
    $clientUpper = 'https://client.example/M';
    $clientLower = 'https://client.example/m';
    $repository->recordConsent($clientUpper, 'Upper', new DateTimeImmutable());
    $repository->recordConsent($clientLower, 'Lower', new DateTimeImmutable());
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $issue = static fn (string $clientId, string $name): string => $facade->issueAuthorizationCode(new App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand($userId, $clientId, $name, 'https://client.example/callback', $challenge, [App\Shared\Enum\OAuthScopeEnum::LeaveRead], 'https://whoisooo.test/mcp'));
    $first = $facade->exchangeAuthorizationCode(new App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand($issue($clientUpper, 'Upper'), $clientUpper, 'https://client.example/callback', $verifier, 'https://whoisooo.test/mcp'));
    $second = $facade->exchangeAuthorizationCode(new App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand($issue($clientLower, 'Lower'), $clientLower, 'https://client.example/callback', $verifier, 'https://whoisooo.test/mcp'));

    expect($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(2);
    $facade->revokeToken($first->refreshToken, $clientUpper);

    expect($facade->validateAccessToken($second->accessToken))->not->toBeNull()
        ->and($facade->validateAccessToken($first->accessToken))->toBeNull();
});

it('refreshes and rotates a token, while a reused refresh token revokes the grant', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $first = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $this->oauthClient->clientId, 'scope' => 'leave:read'], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $second = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($client->getResponse()->getStatusCode())->toBe(200)->and($second['scope'])->toBe('leave:read');
    $connection = self::getContainer()->get(Connection::class);
    expect(json_decode((string) $connection->fetchOne('SELECT scopes FROM oauth_access_token WHERE token_hash = ?', [hash('sha256', $second['access_token'])]), true, 512, JSON_THROW_ON_ERROR))->toBe(['leave:read'])
        ->and(json_decode((string) $connection->fetchOne('SELECT scopes FROM oauth_refresh_token WHERE token_hash = ?', [hash('sha256', $second['refresh_token'])]), true, 512, JSON_THROW_ON_ERROR))->toBe(['leave:read']);
    expect(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($first['access_token']))->toBeNull();

    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $this->oauthClient->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);

    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    expect(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($first['access_token']))->toBeNull()
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($second['access_token']))->toBeNull()
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);
});

it('kills a grant when the real client reuses an authorization code', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $exchange = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier];
    $client->request('POST', '/oauth/token', $exchange, server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $first = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/token', $exchange, server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant');

    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    expect(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($first['access_token']))->toBeNull();
});

it('does not kill the connection when a spent code is replayed with a wrong verifier', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $exchange = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier];
    $client->request('POST', '/oauth/token', $exchange, server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $first = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/token', [...$exchange, 'code_verifier' => str_repeat('wrong', 10)], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant');

    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    expect(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($first['access_token']))->not->toBeNull();
});

it('refuses code exchange for a user deactivated after consent and deletes grants', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    try {
        $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
        $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
        $first = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1);
        $secondCode = tokenEndpointCode($client, $this->oauthClient, $verifier);
        $connection->executeStatement('UPDATE user SET is_active = 0 WHERE email = ?', [TOKEN_ENDPOINT_TEST_USER]);
        $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $secondCode, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
        expect($client->getResponse()->getStatusCode())->toBe(400)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);
    } finally {
        $connection->executeStatement('UPDATE user SET is_active = 1 WHERE email = ?', [TOKEN_ENDPOINT_TEST_USER]);
    }
});

it('refuses refresh for a deactivated user and deletes grants', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    try {
        $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
        $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
        $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1);
        $connection->executeStatement('UPDATE user SET is_active = 0 WHERE email = ?', [TOKEN_ENDPOINT_TEST_USER]);
        $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->oauthClient->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
        expect($client->getResponse()->getStatusCode())->toBe(400)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);
    } finally {
        $connection->executeStatement('UPDATE user SET is_active = 1 WHERE email = ?', [TOKEN_ENDPOINT_TEST_USER]);
    }
});

it('does not give an old read-only token leave:write after re-consent', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $readOnlyCode = tokenEndpointCode($client, $this->oauthClient, $verifier, 'leave:read');
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $readOnlyCode, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $old = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $fullCode = tokenEndpointCode($client, $this->oauthClient, $verifier, 'leave:read leave:write');
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $fullCode, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $new = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($new['scope'])->toBe('leave:read leave:write')
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($old['access_token']))->toBeNull();
});

it('rejects a code exchanged with a different redirect URI', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://other.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant');
});

it('does not kill the connection when a spent code is replayed by another client', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $first = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $other = (object) ['clientId' => 'other-token-client-'.bin2hex(random_bytes(4))];
    self::getContainer()->get(OAuthClientRepositoryInterface::class)->recordConsent($other->clientId, 'Other token client', new DateTimeImmutable());
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $other->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1);

    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    expect(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($first['access_token']))->not->toBeNull();
});

it('ignores a reused refresh token presented by another client', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $first = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $this->oauthClient->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $second = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $other = (object) ['clientId' => 'other-refresh-client-'.bin2hex(random_bytes(4))];
    self::getContainer()->get(OAuthClientRepositoryInterface::class)->recordConsent($other->clientId, 'Other refresh client', new DateTimeImmutable());
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $other->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $connection = self::getContainer()->get(Connection::class);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($second['access_token']))->not->toBeNull();
});

it('refuses a wider scope on refresh', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier, 'leave:read');
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->oauthClient->clientId, 'scope' => 'leave:write'], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_scope');
});

it('refuses an expired refresh token', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    self::getContainer()->get(Connection::class)->executeStatement('UPDATE oauth_refresh_token SET expires_at = ? WHERE token_hash = ?', [(new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), hash('sha256', $tokens['refresh_token'])]);
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->oauthClient->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1);
});

it('refuses refresh with a wrong client_id', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $other = (object) ['clientId' => 'wrong-refresh-client-'.bin2hex(random_bytes(4))];
    self::getContainer()->get(OAuthClientRepositoryInterface::class)->recordConsent($other->clientId, 'Wrong refresh client', new DateTimeImmutable());
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $other->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($tokens['access_token']))->not->toBeNull();
});

it('rejects an expired authorization code', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    self::getContainer()->get(Connection::class)->executeStatement('UPDATE oauth_authorization_code SET expires_at = ? WHERE code_hash = ?', [new DateTimeImmutable('-1 minute')->format('Y-m-d H:i:s'), hash('sha256', $code)]);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant');
});

it('rejects a non-canonical resource at exchange and refresh', function (): void {
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $code = tokenEndpointCode($client, $this->oauthClient, $verifier);
    $payload = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier, 'resource' => 'https://evil.example/mcp'];
    $client->request('POST', '/oauth/token', $payload, server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_target');
    $client->request('POST', '/oauth/token', [...$payload, 'resource' => null], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->oauthClient->clientId, 'resource' => 'https://evil.example/mcp'], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_target');
});

it('answers invalid_request for array-valued parameters', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => ['x'], 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => 'x'], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_request');
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => 'x', 'client_id' => ['x'], 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => 'x'], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_request');
});

it('rate limits the token endpoint per IP', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $ip = '198.51.100.111';
    self::getContainer()->get('limiter.oauth_token')->create($ip)->reset();
    for ($i = 0; $i < 60; ++$i) {
        $client->request('POST', '/oauth/token', [], server: ['REMOTE_ADDR' => $ip]);
        expect($client->getResponse()->getStatusCode())->not->toBe(429);
    }
    $client->request('POST', '/oauth/token', [], server: ['REMOTE_ADDR' => $ip]);

    expect($client->getResponse()->getStatusCode())->toBe(429)
        ->and($client->getResponse()->headers->has('Retry-After'))->toBeTrue()
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('slow_down');
});
