<?php

declare(strict_types=1);

use App\Tests\_fixtures\OAuth\ClientMetadataHttpResponses;
use App\Tests\_fixtures\OAuth\FakeHostResolver;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpClient\Response\MockResponse;

const CIMD_TEST_CLIENT_ID = 'https://claude.ai/oauth/claude-code-client-metadata';

function cimdDocument(string $clientName = 'Claude Code', string $clientId = CIMD_TEST_CLIENT_ID, array $redirectUris = ['http://localhost/callback', 'http://127.0.0.1/callback']): string
{
    return json_encode([
        'client_id' => $clientId,
        'client_name' => $clientName,
        'client_uri' => 'https://claude.ai',
        'redirect_uris' => $redirectUris,
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ], JSON_THROW_ON_ERROR);
}

function cimdAuthorizeQuery(string $redirectUri = 'http://localhost:53682/callback'): array
{
    return [
        'response_type' => 'code',
        'client_id' => CIMD_TEST_CLIENT_ID,
        'redirect_uri' => $redirectUri,
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'leave:read leave:write',
        'resource' => 'https://whoisooo.test/mcp',
        'state' => 'cimd-state',
    ];
}

function prepareCimdAuthorization(): void
{
    $connection = testContainer()->get(Connection::class);
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
    testContainer()->get('cache.global_clearer')->clearPool('oauth.client_metadata_cache');
    $adminUserId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', ['admin@whoisooo.app']);
    $secondUserId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', ['user@whoisooo.app']);
    testContainer()->get('limiter.oauth_authorize_decision')->create($adminUserId)->reset();
    testContainer()->get('limiter.oauth_client_metadata_fetch')->create($adminUserId)->reset();
    testContainer()->get('limiter.oauth_client_metadata_fetch')->create($secondUserId)->reset();
}

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    prepareCimdAuthorization();
});

afterEach(function (): void {
    $connection = testContainer()->get(Connection::class);
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
});

function cimdClient(KernelBrowser $client): KernelBrowser
{
    $client->disableReboot();
    testContainer()->get(FakeHostResolver::class)->answer('claude.ai', ['1.1.1.1']);
    testContainer()->get(ClientMetadataHttpResponses::class)->respond(
        CIMD_TEST_CLIENT_ID,
        new MockResponse(cimdDocument(), ['response_headers' => ['content-type' => 'application/json', 'cache-control' => 'max-age=300']]),
    );
    loginWithBrowserKitForm($client, 'admin@whoisooo.app', '123');

    return $client;
}

it('shows Claude Code with its unverified label, publisher and loopback notice', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery()));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($client->getResponse()->getContent())->toContain('Claude Code')
        ->and($client->getResponse()->getContent())->toContain('(unverified name)')
        ->and($client->getResponse()->getContent())->toContain('Published by claude.ai')
        ->and($client->getResponse()->getContent())->toContain('Access will be sent to an application on this computer.');
});

it('accepts random callback ports on localhost and 127.0.0.1', function (string $redirectUri): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery($redirectUri)));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK);
})->with(['http://localhost:53682/callback', 'http://127.0.0.1:49152/callback']);

it('rejects a redirect URI that the document does not list', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery('http://localhost:53682/other')));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_BAD_REQUEST)
        ->and($client->getResponse()->isRedirect())->toBeFalse()
        ->and($client->getResponse()->getContent())->toContain('Invalid redirect address');
});

it('rejects port 0', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery('http://localhost:0/callback')));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_BAD_REQUEST)
        ->and($client->getResponse()->isRedirect())->toBeFalse()
        ->and($client->getResponse()->getContent())->toContain('Invalid redirect address');
});

it('shows an invalid client page for a document whose client_id differs', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    testContainer()->get(ClientMetadataHttpResponses::class)->respond(
        CIMD_TEST_CLIENT_ID,
        new MockResponse(cimdDocument(clientId: 'https://claude.ai/other'), ['response_headers' => ['content-type' => 'application/json']]),
    );
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery()));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_BAD_REQUEST)
        ->and($client->getResponse()->isRedirect())->toBeFalse()
        ->and($client->getResponse()->getContent())->toContain('Unknown application')
        ->and(testContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_client'))->toBe(0);
});

it('shows the invalid client page for invalid metadata documents', function (string $clientName, array $redirectUris): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    testContainer()->get(ClientMetadataHttpResponses::class)->respond(
        CIMD_TEST_CLIENT_ID,
        new MockResponse(cimdDocument($clientName, redirectUris: $redirectUris), ['response_headers' => ['content-type' => 'application/json']]),
    );
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery()));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_BAD_REQUEST)
        ->and($client->getResponse()->isRedirect())->toBeFalse()
        ->and($client->getResponse()->getContent())->toContain('Unknown application');
})->with([
    ['Bad'.chr(1).'Name', ['http://localhost/callback']],
    ['Claude Code', ['http://example.com/callback']],
]);

it('shows the invalid client page when the host resolves to a private address', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    testContainer()->get(FakeHostResolver::class)->answer('claude.ai', ['10.0.0.1']);
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery()));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_BAD_REQUEST)
        ->and($client->getResponse()->getContent())->toContain('Unknown application')
        ->and(testContainer()->get(ClientMetadataHttpResponses::class)->requests())->toBe([]);
});

it('shows temporarily unavailable when the document host answers 503', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    testContainer()->get(ClientMetadataHttpResponses::class)->respond(
        CIMD_TEST_CLIENT_ID,
        new MockResponse('', ['http_code' => 503, 'response_headers' => ['content-type' => 'application/json']]),
    );
    $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery()));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and($client->getResponse()->getContent())->toContain('Application details unavailable');
});

it('runs the full Claude Code flow', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    testContainer()->get(FakeHostResolver::class)->answer('claude.ai', ['1.1.1.1']);
    testContainer()->get(ClientMetadataHttpResponses::class)->respond(
        CIMD_TEST_CLIENT_ID,
        new MockResponse(cimdDocument(), ['response_headers' => ['content-type' => 'application/json', 'cache-control' => 'max-age=300']]),
    );
    $client->request(Request::METHOD_GET, '/mcp');
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_UNAUTHORIZED)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');

    $client->request(Request::METHOD_GET, '/.well-known/oauth-authorization-server');
    $metadata = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($metadata['client_id_metadata_document_supported'])->toBeTrue()
        ->and($metadata)->not->toHaveKey('registration_endpoint');

    loginWithBrowserKitForm($client, 'admin@whoisooo.app', '123');
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $query = cimdAuthorizeQuery();
    $query['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $crawler = $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query($query));
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK);
    $client->submit($crawler->selectButton('Allow')->form(), [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);
    $location = $client->getResponse()->headers->get('Location');
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_FOUND)
        ->and($location)->toStartWith('http://localhost:53682/callback?code=')
        ->and($location)->toContain('&iss=https%3A%2F%2Fwhoisooo.test&state=cimd-state');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $authorization);

    expect(testContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_client'))->toBe(1)
        ->and(testContainer()->get(Connection::class)->fetchOne('SELECT client_name FROM oauth_client WHERE client_id = ?', [CIMD_TEST_CLIENT_ID]))->toBe('Claude Code');

    $client->request(Request::METHOD_POST, '/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $authorization['code'],
        'client_id' => CIMD_TEST_CLIENT_ID,
        'redirect_uri' => 'http://localhost:53682/callback',
        'code_verifier' => $verifier,
    ], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $tokenPayload = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($tokenPayload)->toHaveKey('access_token');

    $body = mcpPost($client, $tokenPayload['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    expect($body['result']['tools'])->toHaveCount(5);
});

it('approves the client shown even after the metadata cache is cleared', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $client->disableReboot();
    $crawler = $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery()));
    testContainer()->get('cache.global_clearer')->clearPool('oauth.client_metadata_cache');
    testContainer()->get(ClientMetadataHttpResponses::class)->respond(
        CIMD_TEST_CLIENT_ID,
        new MockResponse(cimdDocument('Changed'), ['response_headers' => ['content-type' => 'application/json']]),
    );
    $client->submit($crawler->selectButton('Allow')->form(), [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and(testContainer()->get(Connection::class)->fetchOne('SELECT client_name FROM oauth_client WHERE client_id = ?', [CIMD_TEST_CLIENT_ID]))->toBe('Claude Code')
        ->and(testContainer()->get(ClientMetadataHttpResponses::class)->requests())->toHaveCount(1);
});

it('serves a second consent page from the metadata cache', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $query = '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery());
    $client->request(Request::METHOD_GET, $query);
    $client->request(Request::METHOD_GET, $query);

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(testContainer()->get(ClientMetadataHttpResponses::class)->requests())->toHaveCount(1);
});

it('fetches metadata again after the pool is cleared', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $query = '/oauth/authorize?'.http_build_query(cimdAuthorizeQuery());
    $client->request(Request::METHOD_GET, $query);
    testContainer()->get('cache.global_clearer')->clearPool('oauth.client_metadata_cache');
    $client->request(Request::METHOD_GET, $query);

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(testContainer()->get(ClientMetadataHttpResponses::class)->requests())->toHaveCount(2);
});

it('limits metadata fetches per user and keeps a separate budget for another user', function (): void {
    $client = cimdClient(static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']));
    $responses = testContainer()->get(ClientMetadataHttpResponses::class);
    for ($index = 0; $index <= 10; ++$index) {
        $clientId = sprintf('https://claude.ai/oauth/client-%d', $index);
        $responses->respond($clientId, new MockResponse(cimdDocument(clientId: $clientId), ['response_headers' => ['content-type' => 'application/json']]));
        $client->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query([...cimdAuthorizeQuery(), 'client_id' => $clientId]));
        if (10 === $index) {
            expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_TOO_MANY_REQUESTS)
                ->and($client->getResponse()->headers->get('Retry-After'))->toMatch('/^[1-9][0-9]*$/')
                ->and($client->getResponse()->getContent())->toContain('Application details unavailable');
        }
    }

    $secondUser = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $secondUser->disableReboot();
    $secondClientId = 'https://claude.ai/oauth/second-user';
    $secondResponses = testContainer()->get(ClientMetadataHttpResponses::class);
    $secondResponses->respond($secondClientId, new MockResponse(cimdDocument(clientId: $secondClientId), ['response_headers' => ['content-type' => 'application/json']]));
    loginWithBrowserKitForm($secondUser, 'user@whoisooo.app', '123');
    $secondUser->request(Request::METHOD_GET, '/oauth/authorize?'.http_build_query([...cimdAuthorizeQuery(), 'client_id' => $secondClientId]));

    expect($secondUser->getResponse()->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($secondResponses->requests())->toHaveCount(1);
});
