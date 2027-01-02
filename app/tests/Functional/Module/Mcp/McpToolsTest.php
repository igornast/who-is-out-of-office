<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\Mcp\Service\McpCorsHeaders;
use App\Infrastructure\Doctrine\Entity\User;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

function mcpToolResult(array $body): array
{
    $result = $body['result'] ?? [];
    if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
        return array_merge($result, $result['structuredContent']);
    }
    if (isset($result['content'][0]['text']) && is_string($result['content'][0]['text'])) {
        $decoded = json_decode($result['content'][0]['text'], true);
        if (is_array($decoded)) {
            return array_merge($result, $decoded);
        }
    }

    return is_array($result) ? $result : [];
}

function mcpWeekday(int $daysFromNow): string
{
    $date = new DateTimeImmutable(sprintf('+%d days', $daysFromNow));
    while ((int) $date->format('N') > 5) {
        $date = $date->modify('+1 day');
    }

    return $date->format('Y-m-d');
}

function mcpLeaveTypeId(Connection $connection): string
{
    return (string) $connection->fetchOne('SELECT id FROM leave_request_type WHERE is_affecting_balance = 1 ORDER BY id LIMIT 1');
}

function mcpTrackLeaveRequest(Connection $connection, string $leaveRequestId, int $balanceBefore): void
{
    $GLOBALS['mcpLeaveRequestCleanup'][] = [
        'id' => $leaveRequestId,
        'userId' => (string) $connection->fetchOne('SELECT user_id FROM leave_request WHERE id = ?', [$leaveRequestId]),
        'balanceBefore' => $balanceBefore,
    ];
}

function mcpDeleteLeaveRequest(Connection $connection, string $leaveRequestId, string $userId, int $balanceBefore): void
{
    $connection->executeStatement('DELETE FROM balance_ledger_entry WHERE leave_request_id = ?', [$leaveRequestId]);
    $connection->executeStatement('DELETE FROM leave_request WHERE id = ?', [$leaveRequestId]);
    $connection->executeStatement('UPDATE user SET current_leave_balance = ? WHERE id = ?', [$balanceBefore, $userId]);
}

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    $GLOBALS['mcpLeaveRequestCleanup'] = [];
    $connection = self::getContainer()->get(Connection::class);
    $knownBalances = [
        'user@whoisooo.app' => 24,
        'sofia.bergstrom@whoisooo.app' => 21,
    ];
    $GLOBALS['mcpKnownBalances'] = $knownBalances;
    $GLOBALS['mcpOriginalBalances'] = [];
    foreach ($knownBalances as $email => $knownBalance) {
        $GLOBALS['mcpOriginalBalances'][$email] = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', [$email]);
        $connection->executeStatement('UPDATE user SET current_leave_balance = ? WHERE email = ?', [$knownBalance, $email]);
    }
    foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_authorization_code', 'oauth_grant', 'oauth_client'] as $table) {
        $connection->executeStatement('DELETE FROM '.$table);
    }
});

afterEach(function (): void {
    $connection = self::getContainer()->get(Connection::class);
    foreach ($GLOBALS['mcpLeaveRequestCleanup'] as $cleanup) {
        mcpDeleteLeaveRequest($connection, $cleanup['id'], $cleanup['userId'], $cleanup['balanceBefore']);
    }
    $GLOBALS['mcpLeaveRequestCleanup'] = [];
    foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_authorization_code', 'oauth_grant', 'oauth_client'] as $table) {
        $connection->executeStatement('DELETE FROM '.$table);
    }
    try {
        expect((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']))->toBe($GLOBALS['mcpKnownBalances']['user@whoisooo.app'])
            ->and((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['sofia.bergstrom@whoisooo.app']))->toBe($GLOBALS['mcpKnownBalances']['sofia.bergstrom@whoisooo.app']);
    } finally {
        foreach ($GLOBALS['mcpOriginalBalances'] as $email => $originalBalance) {
            $connection->executeStatement('UPDATE user SET current_leave_balance = ? WHERE email = ?', [$originalBalance, $email]);
        }
        $GLOBALS['mcpOriginalBalances'] = [];
        $GLOBALS['mcpKnownBalances'] = [];
    }
});

it('rejects a write call before the SDK for a read-only token with the complete CORS challenge', function (): void {
    $token = mintMcpAccessToken('user@whoisooo.app', ['leave:read']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ORIGIN' => 'https://whoisooo.test', 'CONTENT_TYPE' => 'application/json'], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => new stdClass()]], JSON_THROW_ON_ERROR));

    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('error="insufficient_scope"')
        ->and($client->getResponse()->headers->get('scope'))->toBeNull()
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('scope="leave:write"')
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('resource_metadata=')
        ->and($client->getResponse()->headers->get('Access-Control-Expose-Headers'))->toBe(McpCorsHeaders::EXPOSE_HEADERS)
        ->and($client->getResponse()->headers->get('Vary'))->toBe('Origin')
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('https://whoisooo.test');
});

it('lists only the caller\'s leave requests', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $johnBalanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $created = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]);
    $createdResult = mcpToolResult($created);
    expect($createdResult['isError'] ?? false)->toBeFalse();
    mcpTrackLeaveRequest($connection, (string) $createdResult['id'], $johnBalanceBefore);
    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_leave_requests', 'arguments' => new stdClass()]]);
    $johnId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', ['user@whoisooo.app']);
    $result = mcpToolResult($body);
    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['leaveRequests'] ?? [])->not->toBeEmpty();
    $actualIds = array_column($result['leaveRequests'], 'id');
    sort($actualIds);
    $expectedIds = $connection->fetchFirstColumn('SELECT id FROM leave_request WHERE user_id = ? ORDER BY id', [$johnId]);
    expect($actualIds)->toBe($expectedIds)
        ->and($actualIds)->not->toContain((string) $connection->fetchOne('SELECT id FROM leave_request WHERE user_id = (SELECT id FROM user WHERE email = ?)', ['sofia.bergstrom@whoisooo.app']));
});

it('filters leave requests by status', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $submit = static fn (): array => mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]);
    $pending = mcpToolResult($submit());
    expect($pending['isError'] ?? false)->toBeFalse();
    mcpTrackLeaveRequest($connection, (string) $pending['id'], $balanceBefore);
    $approved = mcpToolResult($submit());
    expect($approved['isError'] ?? false)->toBeFalse();
    mcpTrackLeaveRequest($connection, (string) $approved['id'], $balanceBefore);
    $connection->executeStatement('UPDATE leave_request SET status = ? WHERE id = ?', ['approved', $approved['id']]);

    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_leave_requests', 'arguments' => ['status' => ['pending']]]]);
    $result = mcpToolResult($body);
    $ids = array_column($result['leaveRequests'] ?? [], 'id');
    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['leaveRequests'] ?? [])->not->toBeEmpty()
        ->and($ids)->toContain($pending['id'])
        ->and($ids)->not->toContain($approved['id']);
    foreach ($result['leaveRequests'] as $request) {
        expect($request['status'])->toBe('pending');
    }
});

it('rejects an invalid leave request status', function (): void {
    $token = mintMcpAccessToken('user@whoisooo.app');
    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_leave_requests', 'arguments' => ['status' => ['bogus']]]]);

    expect($body['error']['code'])->toBe(-32602);
});

it('returns each user\'s own balance', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balances = [];
    foreach (['user@whoisooo.app', 'sofia.bergstrom@whoisooo.app'] as $email) {
        $token = mintMcpAccessToken($email);
        $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_leave_balance', 'arguments' => new stdClass()]]);
        $expected = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', [$email]);
        $result = mcpToolResult($body);
        expect($result['isError'] ?? false)->toBeFalse()
            ->and($result['currentBalanceDays'])->toBe($expected);
        $balances[$email] = $result['currentBalanceDays'];
    }
    expect($balances['user@whoisooo.app'])->not->toBe($balances['sofia.bergstrom@whoisooo.app']);
});

it('submits a leave request through the same rules as the UI', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]);
    $result = mcpToolResult($body);
    mcpTrackLeaveRequest($connection, (string) $result['id'], $balanceBefore);
    expect($result['isError'] ?? false)->toBeFalse();
    $id = (string) ($result['id'] ?? '');
    expect($connection->fetchOne('SELECT status FROM leave_request WHERE id = ?', [$id]))->toBe('pending')
        ->and($connection->fetchOne('SELECT source FROM balance_ledger_entry WHERE leave_request_id = ? AND type = ?', [$id, 'usage']))->toBe('mcp');
});

it('submits a leave request when slack has an empty DSN', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    withEnvOverride('SLACK_DSN', '', function () use ($token, $connection, $balanceBefore): void {
        self::ensureKernelShutdown();
        $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]);
        $result = mcpToolResult($body);
        if (isset($result['id'])) {
            mcpTrackLeaveRequest($connection, (string) $result['id'], $balanceBefore);
        }

        expect($result['isError'] ?? false)->toBeFalse()
            ->and($connection->fetchOne('SELECT status FROM leave_request WHERE id = ?', [$result['id'] ?? '']))->toBe('pending');
    });
});

it('refuses a submit inside the minimum notice window with the rule message', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $today = new DateTimeImmutable('today')->format('Y-m-d');
    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => $today, 'endDate' => $today]]]);
    $result = mcpToolResult($body);
    if (isset($result['id'])) {
        mcpTrackLeaveRequest($connection, (string) $result['id'], $balanceBefore);
    }
    expect($result['isError'] ?? false)->toBeTrue()
        ->and(json_encode($body))->toContain('advance');
});

it('refuses a submit larger than the balance', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $start = mcpWeekday(40);
    $end = new DateTimeImmutable($start)->modify('+30 weekdays')->format('Y-m-d');
    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => $start, 'endDate' => $end]]]);
    $result = mcpToolResult($body);
    if (isset($result['id'])) {
        mcpTrackLeaveRequest($connection, (string) $result['id'], $balanceBefore);
    }
    expect($result['isError'] ?? false)->toBeTrue()
        ->and(json_encode($body))->toContain('balance');
});

it('submit rejects malformed, impossible, out-of-window and reversed dates', function (string $start, string $end, string $message): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $body = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => $start, 'endDate' => $end]]]);
    $result = mcpToolResult($body);
    if (isset($result['id'])) {
        mcpTrackLeaveRequest($connection, (string) $result['id'], $balanceBefore);
    }
    expect($result['isError'] ?? false)->toBeTrue()
        ->and(json_encode($body))->toContain($message);
})->with([
    ['2026-02-30', '2026-03-01', 'YYYY-MM-DD'],
    ['12/24/2026', '12/25/2026', 'YYYY-MM-DD'],
    ['9999-01-01', '9999-01-02', 'YYYY-MM-DD'],
    [mcpWeekday(50), mcpWeekday(40), 'on or after'],
]);

it('answers a wrong JSON type with JSON-RPC -32602', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $body = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => 123, 'endDate' => mcpWeekday(40)]]]);
    expect($body['error']['code'] ?? null)->toBe(-32602);
});

it('returns balance and leave types', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $balanceBody = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_leave_balance', 'arguments' => new stdClass()]]);
    $balance = mcpToolResult($balanceBody);
    $expected = $connection->fetchAssociative('SELECT current_leave_balance, annual_leave_allowance, absence_balance_reset_day FROM user WHERE email = ?', ['user@whoisooo.app']);
    expect($balance['isError'] ?? false)->toBeFalse()
        ->and($balance['currentBalanceDays'])->toBe((int) $expected['current_leave_balance'])
        ->and($balance['annualAllowanceDays'])->toBe((int) $expected['annual_leave_allowance'])
        ->and($balance['balanceResetDate'])->toBe(new DateTimeImmutable($expected['absence_balance_reset_day'])->format('Y-m-d'));
    $body = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_leave_types', 'arguments' => new stdClass()]]);
    expect(mcpToolResult($body)['leaveTypes'] ?? null)->toBeArray();
});

it('cannot withdraw another user\'s request and reveals nothing', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $sofiaBalanceBefore = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['sofia.bergstrom@whoisooo.app']);
    $otherBody = mcpPost(static::createClient(), mintMcpAccessToken('sofia.bergstrom@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]);
    $otherId = (string) (mcpToolResult($otherBody)['id'] ?? '');
    mcpTrackLeaveRequest($connection, $otherId, $sofiaBalanceBefore);
    $sofiaBalanceAfterSubmit = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['sofia.bergstrom@whoisooo.app']);
    $unknownBody = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'withdraw_leave_request', 'arguments' => ['leaveRequestId' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']]]);
    $foreignBody = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'withdraw_leave_request', 'arguments' => ['leaveRequestId' => $otherId]]]);
    $unknownText = $unknownBody['result']['content'][0]['text'] ?? null;
    $foreignText = $foreignBody['result']['content'][0]['text'] ?? null;
    expect(mcpToolResult($unknownBody)['isError'] ?? false)->toBeTrue()
        ->and(mcpToolResult($foreignBody)['isError'] ?? false)->toBeTrue()
        ->and($unknownText)->toBeString()
        ->and($foreignText)->toBe($unknownText)
        ->and($connection->fetchOne('SELECT status FROM leave_request WHERE id = ?', [$otherId]))->toBe('pending')
        ->and((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['sofia.bergstrom@whoisooo.app']))->toBe($sofiaBalanceAfterSubmit)
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM balance_ledger_entry WHERE leave_request_id = ? AND type = ?', [$otherId, 'restoration']))->toBe(0);
});

it('withdraws the caller\'s pending request and restores the balance', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $before = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $submitted = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]);
    $submittedResult = mcpToolResult($submitted);
    $id = (string) ($submittedResult['id'] ?? '');
    mcpTrackLeaveRequest($connection, $id, $before);
    expect($submittedResult['isError'] ?? false)->toBeFalse()
        ->and($submittedResult['workDays'])->toBe(1)
        ->and((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']))->toBeLessThan($before)
        ->and((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']))->toBe($before - $submittedResult['workDays']);
    $withdrawn = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'withdraw_leave_request', 'arguments' => ['leaveRequestId' => $id]]]);

    expect(mcpToolResult($withdrawn)['status'] ?? null)->toBe('withdrawn')
        ->and((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']))->toBe($before);
});

it('keeps the caller\'s approved request once it has started', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $before = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $token = mintMcpAccessToken('user@whoisooo.app');
    $submitted = mcpToolResult(mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => ['leaveTypeId' => mcpLeaveTypeId($connection), 'startDate' => mcpWeekday(40), 'endDate' => mcpWeekday(40)]]]));
    $id = (string) ($submitted['id'] ?? '');
    mcpTrackLeaveRequest($connection, $id, $before);
    $connection->executeStatement('UPDATE leave_request SET status = ?, start_date = ? WHERE id = ?', ['approved', new DateTimeImmutable('today')->format('Y-m-d H:i:s'), $id]);

    $body = mcpPost(static::createClient(), $token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'withdraw_leave_request', 'arguments' => ['leaveRequestId' => $id]]]);

    expect(mcpToolResult($body)['isError'] ?? false)->toBeTrue()
        ->and($body['result']['content'][0]['text'] ?? null)->toBe('Approved leave can only be withdrawn before its start date. Call list_leave_requests to check the dates.')
        ->and($connection->fetchOne('SELECT status FROM leave_request WHERE id = ?', [$id]))->toBe('approved')
        ->and((int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']))->toBe($before - $submitted['workDays']);
});

it('runs a tools/call in the 2026-07-28 era', function (): void {
    $client = static::createClient();
    $body = mcpPost($client, mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_leave_types', 'arguments' => new stdClass(), '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass()]]], ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => 'list_leave_types']);
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(mcpToolResult($body)['leaveTypes'] ?? null)->toBeArray();
});

it('has no user id in any tool input schema', function (): void {
    $body = mcpPost(static::createClient(), mintMcpAccessToken('user@whoisooo.app'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    $tools = $body['result']['tools'] ?? [];
    expect($tools)->toHaveCount(5);
    foreach ($tools as $tool) {
        foreach (array_keys((array) ($tool['inputSchema']['properties'] ?? [])) as $property) {
            expect($property)->not->toMatch('/user/i');
        }
        foreach ($tool['inputSchema']['required'] ?? [] as $required) {
            expect($required)->not->toMatch('/user/i');
        }
    }
});

it('a token narrowed on refresh cannot submit', function (): void {
    $facade = self::getContainer()->get(OAuthFacadeInterface::class);
    $oauthClient = (object) ['clientId' => 'mcp-narrowing-client-'.bin2hex(random_bytes(4))];
    self::getContainer()->get(OAuthClientRepositoryInterface::class)->recordConsent($oauthClient->clientId, 'MCP narrowing test', new DateTimeImmutable());
    $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = $facade->issueAuthorizationCode(new IssueAuthorizationCodeCommand($user->id->toString(), $oauthClient->clientId, 'MCP narrowing test', 'https://client.example/callback', $challenge, [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite], 'https://whoisooo.test/mcp'));
    $tokens = $facade->exchangeAuthorizationCode(new ExchangeAuthorizationCodeCommand($code, $oauthClient->clientId, 'https://client.example/callback', $verifier, 'https://whoisooo.test/mcp'));
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens->refreshToken, 'client_id' => $oauthClient->clientId, 'scope' => 'leave:read'], server: ['REMOTE_ADDR' => uniqueTestIp()]);
    $narrowed = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $client->request('POST', '/mcp', server: ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer '.$narrowed['access_token'], 'CONTENT_TYPE' => 'application/json'], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request', 'arguments' => new stdClass()]], JSON_THROW_ON_ERROR));

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_FORBIDDEN)
        ->and($client->getResponse()->headers->get('WWW-Authenticate'))->toContain('error="insufficient_scope"');
});
