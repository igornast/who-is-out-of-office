<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Shared\Facade\OAuthFacadeInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

function revocationEndpointCode(KernelBrowser $client, object $oauthClient, string $verifier): string
{
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    loginWithBrowserKitForm($client, 'admin@whoisooo.app', '123');
    $query = ['response_type' => 'code', 'client_id' => $oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'scope' => 'leave:read leave:write', 'resource' => 'https://whoisooo.test/mcp', 'state' => 'revoke-state'];
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($query));
    $client->submit($crawler->selectButton('Allow')->form(), [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);
    $location = $client->getResponse()->headers->get('Location');
    if (!is_string($location)) {
        throw new RuntimeException(sprintf('Authorization failed (%d): %s', $client->getResponse()->getStatusCode(), $client->getResponse()->getContent()));
    }
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    return (string) $params['code'];
}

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
    $userId = $connection->fetchOne('SELECT id FROM user WHERE email = ?', ['admin@whoisooo.app']);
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

it('answers 200 and revokes an existing token without exposing token state', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $code = revocationEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $this->oauthClient->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('no-store')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($tokens['access_token']))->toBeNull();
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->oauthClient->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant');
});

it('does not revoke another client token', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $code = revocationEndpointCode($client, $this->oauthClient, $verifier);
    $client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->oauthClient->clientId, 'redirect_uri' => 'https://client.example/callback', 'code_verifier' => $verifier], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokens = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $other = (object) ['clientId' => 'other-revoke-client-'.bin2hex(random_bytes(4))];
    self::getContainer()->get(OAuthClientRepositoryInterface::class)->recordConsent($other->clientId, 'Other revoke client', new DateTimeImmutable());
    $client->request('POST', '/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $other->clientId], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(1)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($tokens['access_token']))->not->toBeNull();
});

it('rate limits the revocation endpoint per IP', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $ip = '198.51.100.112';
    self::getContainer()->get('limiter.oauth_revoke')->create($ip)->reset();
    for ($i = 0; $i < 60; ++$i) {
        $client->request('POST', '/oauth/revoke', [], server: ['REMOTE_ADDR' => $ip]);
        expect($client->getResponse()->getStatusCode())->not->toBe(429);
    }
    $client->request('POST', '/oauth/revoke', [], server: ['REMOTE_ADDR' => $ip]);

    expect($client->getResponse()->getStatusCode())->toBe(429)
        ->and($client->getResponse()->headers->has('Retry-After'))->toBeTrue();
});

it('answers 200 for an unknown token', function (): void {
    $client = static::createClient([], ['REMOTE_ADDR' => uniqueTestIp()]);
    $client->request('POST', '/oauth/revoke', ['token' => 'ooo_rt_unknown', 'client_id' => 'unknown'], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(200);
});
