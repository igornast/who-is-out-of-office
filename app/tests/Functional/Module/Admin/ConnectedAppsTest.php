<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

function connectedAppsGrant(string $email, string $name, array $scopes = ['leave:read'], ?string $clientId = null): array
{
    $container = testContainer();
    $facade = $container->get(OAuthFacadeInterface::class);
    $client = (object) ['clientId' => $clientId ?? 'https://client.example/oauth/metadata/'.bin2hex(random_bytes(4))];
    $container->get(OAuthClientRepositoryInterface::class)->recordConsent($client->clientId, $name, new DateTimeImmutable());
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $user = $container->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
    $code = $facade->issueAuthorizationCode(new IssueAuthorizationCodeCommand(
        $user->id->toString(),
        $client->clientId,
        $name,
        'https://client.example/callback',
        $challenge,
        array_map(static fn (string $scope): OAuthScopeEnum => OAuthScopeEnum::from($scope), $scopes),
        'https://whoisooo.test/mcp',
    ));
    $pair = $facade->exchangeAuthorizationCode(new ExchangeAuthorizationCodeCommand(
        $code,
        $client->clientId,
        'https://client.example/callback',
        $verifier,
        'https://whoisooo.test/mcp',
    ));

    return [
        'grant' => $facade->getGrantsForUser($user->id->toString())[0],
        'accessToken' => $pair->accessToken,
    ];
}

function connectedAppsCsrfToken(): string
{
    return testContainer()->get(CsrfTokenManagerInterface::class)->getToken('oauth_grant_revoke')->getValue();
}

function submitConnectedAppsRevoke(KernelBrowser $client, string $grantId, ?string $token, array $server = []): void
{
    $fields = ['grantId' => $grantId];
    if (null !== $token) {
        $fields['_token'] = $token;
    }

    $client->request(
        'POST',
        '/app/settings/connected-apps/revoke',
        ['revoke_connected_app_form' => $fields],
        server: array_merge(['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on'], $server),
    );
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
    self::getContainer()->get('limiter.mcp_request')->create((string) $userId)->reset();
});

afterEach(function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $connection->executeStatement('DELETE FROM oauth_access_token');
    $connection->executeStatement('DELETE FROM oauth_refresh_token');
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
});

it('lists only the current user connected apps with client details and scopes', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    connectedAppsGrant('admin@whoisooo.app', 'My Calendar', ['leave:read', 'leave:write']);
    connectedAppsGrant('user@whoisooo.app', 'Other Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->toContain('My Calendar')
        ->and($client->getResponse()->getContent())->toContain('client.example')
        ->and($client->getResponse()->getContent())->toContain('Leave requests')
        ->and($client->getResponse()->getContent())->toContain('Write leave requests')
        ->and($client->getResponse()->getContent())->not->toContain('Other Calendar')
        ->and($client->getCrawler()->filter('.connected-apps-card .settings-card-title')->count())->toBe(0)
        ->and($client->getCrawler()->filter('.connected-apps-connect-card')->count())->toBe(1);
});

it('shows static clients as administrator-added and metadata clients by publisher host', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    connectedAppsGrant('admin@whoisooo.app', 'Static client', ['leave:read'], 'whoisooo-test-client');
    connectedAppsGrant('admin@whoisooo.app', 'Claude Code', ['leave:read'], 'https://claude.ai/oauth/claude-code-client-metadata');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);
    $client->request('GET', '/app/settings/connected-apps');
    $staticClientRow = $client->getCrawler()->filter('tbody tr')->reduce(
        static fn (Crawler $row): bool => 'Static client' === trim($row->filter('.connected-apps-name')->text()),
    );
    $metadataClientRow = $client->getCrawler()->filter('tbody tr')->reduce(
        static fn (Crawler $row): bool => 'Claude Code' === trim($row->filter('.connected-apps-name')->text()),
    );

    expect($client->getCrawler()->filter('thead th')->eq(1)->text())->toBe('Publisher')
        ->and($staticClientRow->filter('.connected-apps-host')->text())->toContain('Added by your administrator')
        ->and($metadataClientRow->filter('.connected-apps-host')->text())->toContain('claude.ai');
});

it('revokes a connection and its token stops working on /mcp', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    ['grant' => $grant, 'accessToken' => $accessToken] = connectedAppsGrant('admin@whoisooo.app', 'Revoked Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    mcpPost($client, $accessToken, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    $crawler = $client->request('GET', '/app/settings/connected-apps');
    $form = $crawler->filter(sprintf('form[data-grant-id="%s"]', $grant->id))->form();
    $client->request('POST', $form->getUri(), $form->getPhpValues(), server: ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->getStatusCode())->toBe(302);
    $client->request('POST', '/mcp', server: [
        'HTTP_HOST' => 'whoisooo.test',
        'HTTPS' => 'on',
        'HTTP_AUTHORIZATION' => 'Bearer '.$accessToken,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));

    expect($client->getResponse()->getStatusCode())->toBe(401);
});

it('cannot revoke another users grant and uses the same not found response as an unknown grant', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    ['grant' => $grant, 'accessToken' => $accessToken] = connectedAppsGrant('user@whoisooo.app', 'Foreign Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    submitConnectedAppsRevoke($client, $grant->id, connectedAppsCsrfToken(), ['HTTP_ORIGIN' => 'https://whoisooo.test']);
    $client->followRedirect();
    $foreignResponse = $client->getResponse()->getContent();
    submitConnectedAppsRevoke($client, Uuid::uuid4()->toString(), connectedAppsCsrfToken(), ['HTTP_ORIGIN' => 'https://whoisooo.test']);
    $client->followRedirect();

    expect($foreignResponse)->toContain('Connection not found.')
        ->and($client->getResponse()->getContent())->toContain('Connection not found.')
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($accessToken))->not->toBeNull()
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->getGrantsForUser($grant->userId))->toHaveCount(1);
});

it('rejects a revoke with a foreign origin and no valid csrf token', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    ['grant' => $grant] = connectedAppsGrant('admin@whoisooo.app', 'Protected Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    submitConnectedAppsRevoke($client, $grant->id, null, ['HTTP_ORIGIN' => 'https://evil.example']);

    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->getGrantsForUser($grant->userId))->toHaveCount(1);
});

it('rejects a revoke with a missing or malformed token', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    ['grant' => $grant] = connectedAppsGrant('admin@whoisooo.app', 'CSRF Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    submitConnectedAppsRevoke($client, $grant->id, 'invalid-token', ['HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->getGrantsForUser($grant->userId))->toHaveCount(1);
});

it('rejects a revoke with a foreign origin and a well-formed csrf token', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    ['grant' => $grant] = connectedAppsGrant('admin@whoisooo.app', 'Origin Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    submitConnectedAppsRevoke($client, $grant->id, connectedAppsCsrfToken(), ['HTTP_ORIGIN' => 'https://evil.example']);

    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and(self::getContainer()->get(OAuthFacadeInterface::class)->getGrantsForUser($grant->userId))->toHaveCount(1);
});

it('shows the empty state without repeating the resource', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->toContain('claude mcp add --transport http whoisooo https://whoisooo.test/mcp')
        ->and($client->getCrawler()->filter('.connected-apps-empty')->text())->toContain('No application is connected yet.')
        ->and($client->getCrawler()->filter('.connected-apps-empty')->text())->not->toContain('https://whoisooo.test/mcp');
});

it('shows Claude Code and Codex connect commands when MCP is on', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    $content = $client->getResponse()->getContent();
    $clipboardElements = $client->getCrawler()->filter('[data-controller="clipboard"]');

    expect($content)->toContain('claude mcp add --transport http whoisooo https://whoisooo.test/mcp')
        ->and($content)->toContain('codex mcp add whoisooo --url https://whoisooo.test/mcp')
        ->and($content)->toContain('Claude Code')
        ->and($content)->toContain('Then run /mcp in Claude Code, pick whoisooo and sign in.')
        ->and($content)->toContain('Codex')
        ->and($content)->toContain('Codex opens the sign-in page straight away. To sign in again later, run codex mcp login whoisooo.')
        ->and($content)->toContain('Any other MCP client can connect to https://whoisooo.test/mcp if it supports client ID metadata documents.')
        ->and($clipboardElements)->toHaveCount(2)
        ->and($clipboardElements->eq(0)->attr('data-clipboard-text-value'))->toBe('claude mcp add --transport http whoisooo https://whoisooo.test/mcp')
        ->and($clipboardElements->eq(1)->attr('data-clipboard-text-value'))->toBe('codex mcp add whoisooo --url https://whoisooo.test/mcp');
});

it('hides the connect command when MCP is off', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->allows('isMcpEnabled')->andReturn(false);
    testContainer()->set(AppSettingsFacadeInterface::class, $settings);
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->not->toContain('claude mcp add --transport http whoisooo https://whoisooo.test/mcp')
        ->and($client->getResponse()->getContent())->not->toContain('codex mcp add whoisooo --url https://whoisooo.test/mcp')
        ->and($client->getResponse()->getContent())->not->toContain('data-controller="clipboard"');
});

it('hides the connect command when the OAuth server is misconfigured', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->not->toContain('claude mcp add --transport http whoisooo https://whoisooo.test/mcp')
        ->and($client->getResponse()->getContent())->not->toContain('codex mcp add whoisooo --url https://whoisooo.test/mcp')
        ->and($client->getResponse()->getContent())->not->toContain('data-controller="clipboard"');
});

it('shows a translated unavailable note when OAuth metadata is misconfigured', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    connectedAppsGrant('admin@whoisooo.app', 'Unavailable Calendar');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->toContain('Connected apps are not available right now.');
});

it('renders the connected apps sidebar item', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getContent())->toContain('data-lucide="bot"')
        ->and($client->getResponse()->getContent())->toContain('Connected Apps');
});

it('requires login to view connected apps', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);

    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(302)
        ->and($client->getResponse()->headers->get('Location'))->toContain('/login');
});
