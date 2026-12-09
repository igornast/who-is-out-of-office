<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    $connection = self::getContainer()->get(Connection::class);
    foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_authorization_code', 'oauth_grant', 'oauth_client'] as $table) {
        $connection->executeStatement('DELETE FROM '.$table);
    }
    $userId = $connection->fetchOne('SELECT id FROM user WHERE email = ?', ['admin@whoisooo.app']);
    self::getContainer()->get('limiter.mcp_request')->create((string) $userId)->reset();
});

afterEach(function (): void {
    $connection = self::getContainer()->get(Connection::class);
    foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_authorization_code', 'oauth_grant', 'oauth_client'] as $table) {
        $connection->executeStatement('DELETE FROM '.$table);
    }
});

it('rejects a request without a token with 401 and a resource_metadata challenge', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json']);

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('Bearer resource_metadata=')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('scope="leave:read leave:write"')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->not->toContain('error=')
        ->and($client->getResponse()->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate')
        ->and($client->getResponse()->headers->get('Vary'))->toContain('Origin');
});

it('rejects a valid query-string access token without an Authorization header', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp?access_token='.urlencode($token), server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('Bearer ');
});

it('rejects HEAD without a token with 401', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('HEAD', '/mcp');

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');
});

it('rejects an unknown token with 401 invalid_token', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer unknown', 'CONTENT_TYPE' => 'application/json']);

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');
});

it('answers OPTIONS /mcp with 204 and no authentication', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://whoisooo.test']);
    $client->request('OPTIONS', '/mcp');

    expect($client->getResponse()->getStatusCode())->toBe(204)
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('https://whoisooo.test')
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Methods'))->toContain('POST')
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Headers'))->toContain('Authorization')
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Headers'))->toContain('Mcp-Method')
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Headers'))->toContain('Mcp-Name')
        ->and($client->getResponse()->headers->get('Access-Control-Max-Age'))->toBe('600');

    $client->request('OPTIONS', '/mcp', server: ['HTTP_ORIGIN' => 'https://evil.example']);
    expect($client->getResponse()->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

it('answers GET with 405', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

    expect($client->getResponse()->getStatusCode())->toBe(405);
});

it('answers an authenticated DELETE with 405 and no session id', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('DELETE', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

    expect($client->getResponse()->getStatusCode())->toBe(405)
        ->and($client->getResponse()->headers->has('Mcp-Session-Id'))->toBeFalse();
});

it('rejects an expired access token', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    self::getContainer()->get(Connection::class)->executeStatement('UPDATE oauth_access_token SET expires_at = ? WHERE token_hash = ?', [new DateTimeImmutable('-1 minute')->format('Y-m-d H:i:s'), hash('sha256', $token)]);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(401);
    expect($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');
});

it('rejects a token of a revoked connection', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM oauth_grant');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');
});

it('rejects a token whose grant targets another resource', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    self::getContainer()->get(Connection::class)->executeStatement('UPDATE oauth_grant SET resource = ? WHERE id = (SELECT oauth_grant_id FROM oauth_access_token WHERE token_hash = ?)', ['https://other.example/mcp', hash('sha256', $token)]);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=');
});

it('rejects a deactivated user on the next call and deletes their grants', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $connection = self::getContainer()->get(Connection::class);
    try {
        $connection->executeStatement('UPDATE user SET is_active = 0 WHERE email = ?', ['admin@whoisooo.app']);
        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{}');
        expect($client->getResponse()->getStatusCode())->toBe(401)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);
    } finally {
        $connection->executeStatement('UPDATE user SET is_active = 1 WHERE email = ?', ['admin@whoisooo.app']);
    }
});

it('rejects a user with a pending invitation with 401, not 403, and deletes their grants', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $connection = self::getContainer()->get(Connection::class);
    $userId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', ['admin@whoisooo.app']);
    try {
        $connection->executeStatement('INSERT INTO invitation (id, token, user_id, created_at) VALUES (?, ?, ?, ?)', [Uuid::uuid4()->toString(), 'mcp-pending-'.bin2hex(random_bytes(5)), $userId, new DateTimeImmutable()->format('Y-m-d H:i:s')]);
        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{}');
        expect($client->getResponse()->getStatusCode())->toBe(401)
            ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('Bearer ')
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant'))->toBe(0);
    } finally {
        $connection->executeStatement('DELETE FROM invitation WHERE user_id = ?', [$userId]);
    }
});

it('answers initialize for a 2025-11-25 client with serverInfo', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $body = mcpPost($client, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1.0']]]);

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($body['result']['serverInfo'])->toBe([
            'name' => "Who's OOO",
            'version' => '1.0.0',
            'description' => 'Staff leave planner. Lets you view your leave and submit or withdraw leave requests.',
            'title' => "Who's OOO",
        ])
        ->and($body['result']['instructions'])->toContain("Who's OOO is a staff leave planner.");
});

it('answers server/discover for a 2026-07-28 client', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $body = mcpPost($client, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()]]], ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'server/discover']);

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($body['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'])->toBe("Who's OOO");
});

it('rejects server/discover without client capabilities', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
        'HTTP_MCP_METHOD' => 'server/discover',
        'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]], JSON_THROW_ON_ERROR));

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['code'])->toBe(-32602);
});

it('rejects 2026-07-28 server/discover without the MCP method header', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
        'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()]]], JSON_THROW_ON_ERROR));

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['code'])->toBe(-32020);
});

it('answers tools/list', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $body = mcpPost($client, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

    $tools = array_column($body['result']['tools'], null, 'name');

    expect($client->getResponse()->getStatusCode())->toBe(200)->and($body['result']['tools'])->toHaveCount(5)
        ->and($tools['list_leave_requests']['title'])->toBe('List my leave requests')
        ->and($tools['get_leave_balance']['title'])->toBe('Get my leave balance')
        ->and($tools['list_leave_types']['title'])->toBe('List leave types')
        ->and($tools['submit_leave_request']['title'])->toBe('Submit a leave request')
        ->and($tools['withdraw_leave_request']['title'])->toBe('Withdraw a leave request')
        ->and($tools['list_leave_requests']['annotations'])->toBe(['readOnlyHint' => true, 'openWorldHint' => false])
        ->and($tools['get_leave_balance']['annotations'])->toBe(['readOnlyHint' => true, 'openWorldHint' => false])
        ->and($tools['list_leave_types']['annotations'])->toBe(['readOnlyHint' => true, 'openWorldHint' => false])
        ->and($tools['submit_leave_request']['annotations'])->toBe(['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false])
        ->and($tools['withdraw_leave_request']['annotations'])->toBe(['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false])
        ->and($tools['list_leave_requests']['description'])->toStartWith("Returns the signed-in user's own leave requests")
        ->and($tools['get_leave_balance']['description'])->toStartWith("Returns the signed-in user's leave balance")
        ->and($tools['list_leave_types']['description'])->toStartWith('Returns the leave types that can be requested')
        ->and($tools['submit_leave_request']['description'])->toStartWith('Creates a leave request for the signed-in user')
        ->and($tools['withdraw_leave_request']['description'])->toStartWith("Withdraws one of the signed-in user's own requests")
        ->and($tools['list_leave_requests']['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($tools['get_leave_balance']['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($tools['list_leave_types']['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($tools['submit_leave_request']['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($tools['withdraw_leave_request']['inputSchema']['additionalProperties'])->toBeFalse();
    expect($client->getResponse()->headers->get('Vary'))->toContain('Origin');
});

it('rejects a foreign Origin on POST with 403', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ORIGIN' => 'https://evil.example'], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(403);
});

it('does not set a session cookie', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    mcpPost($client, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

    expect($client->getResponse()->headers->getCookies())->toBe([]);
});

it('rate limits a user with 429', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $userId = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM user WHERE email = ?', ['admin@whoisooo.app']);
    self::getContainer()->get('limiter.mcp_request')->create((string) $userId)->reset();
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    for ($i = 1; $i <= 121; ++$i) {
        mcpPost($client, $token, ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'tools/list']);
        if (121 === $i) {
            expect($client->getResponse()->getStatusCode())->toBe(429)
                ->and((int) $client->getResponse()->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)
                ->and($client->getResponse()->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate')
                ->and($client->getResponse()->headers->get('Access-Control-Expose-Headers'))->toContain('Retry-After');
        } else {
            expect($client->getResponse()->getStatusCode())->not->toBe(429);
        }
    }
});

it('rejects a foreign Host header with 400 via trusted hosts', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: [
        'HTTP_HOST' => 'evil.example',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'CONTENT_TYPE' => 'application/json',
    ], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(400);
});

it('rejects a Host header outside the OAuth issuer with 403', function (): void {
    $token = mintMcpAccessToken('admin@whoisooo.app');
    $client = static::createClient([], ['HTTP_HOST' => 'localhost', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: [
        'HTTP_HOST' => 'localhost',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'CONTENT_TYPE' => 'application/json',
    ], content: '{}');

    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and($client->getResponse()->getContent())->toContain('Invalid Host header');
});
