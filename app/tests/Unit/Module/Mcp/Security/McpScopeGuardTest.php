<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpScopeGuard;
use App\Module\Mcp\Tool\McpToolInterface;
use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\OAuthFacadeInterface;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ServiceProviderInterface;

function scopeGuardTool(string $name, OAuthScopeEnum $scope): McpToolInterface
{
    return new class ($name, $scope) implements McpToolInterface {
        public function __construct(private string $name, private OAuthScopeEnum $scope)
        {
        }

        public function name(): string
        {
            return $this->name;
        }

        public function descriptionKey(): string
        {
            return 'stub';
        }

        public function titleKey(): string
        {
            return 'stub.title';
        }

        public function inputSchema(): array
        {
            return ['type' => 'object', 'properties' => new stdClass()];
        }

        public function annotations(): ToolAnnotations
        {
            return new ToolAnnotations();
        }

        public function requiredScope(): OAuthScopeEnum
        {
            return $this->scope;
        }

        public function requiredRole(): RoleEnum
        {
            return RoleEnum::User;
        }
    };
}

function scopeGuardRequest(array $payload): Request
{
    return Request::create('/mcp', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));
}

function scopeGuardMetadata(): OAuthServerMetadataDTO
{
    return new OAuthServerMetadataDTO('https://whoisooo.test', 'https://whoisooo.test/mcp', 'https://whoisooo.test/oauth/authorize', 'https://whoisooo.test/oauth/token', 'https://whoisooo.test/oauth/revoke', 'https://whoisooo.test/.well-known/oauth-protected-resource/mcp', 'whoisooo.test', ['leave:read', 'leave:write'], ['leave:read', 'leave:write']);
}

it('returns an insufficient scope challenge for a write tool on a read-only token', function (): void {
    $tool = scopeGuardTool('submit_leave_request', OAuthScopeEnum::LeaveWrite);
    $locator = mock(ServiceProviderInterface::class);
    $locator->expects('getProvidedServices')->andReturn(['submit' => McpToolInterface::class]);
    $locator->expects('get')->with('submit')->andReturn($tool);
    $oauth = mock(OAuthFacadeInterface::class);
    $oauth->expects('getServerMetadata')->andReturn(scopeGuardMetadata());

    $response = new McpScopeGuard($locator, $oauth)->check(scopeGuardRequest([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'submit_leave_request'],
    ]), new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]));

    expect($response?->getStatusCode())->toBe(403)
        ->and($response?->headers->get('WWW-Authenticate'))->toContain('error="insufficient_scope"')
        ->and($response?->headers->get('WWW-Authenticate'))->toContain('scope="leave:write"')
        ->and($response?->headers->get('WWW-Authenticate'))->toContain('resource_metadata=')
        ->and($response?->headers->has('Access-Control-Expose-Headers'))->toBeFalse()
        ->and($response?->headers->has('Vary'))->toBeFalse();
});

it('passes read calls, non-tool calls and malformed bodies', function (): void {
    $locator = mock(ServiceProviderInterface::class);
    $locator->expects('getProvidedServices')->andReturn([]);
    $oauth = mock(OAuthFacadeInterface::class);
    $guard = new McpScopeGuard($locator, $oauth);
    $principal = new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);

    expect($guard->check(scopeGuardRequest(['method' => 'tools/list']), $principal))->toBeNull()
        ->and($guard->check(scopeGuardRequest(['method' => 'tools/call', 'params' => ['name' => 'unknown']]), $principal))->toBeNull()
        ->and($guard->check(Request::create('/mcp', 'POST', content: '{'), $principal))->toBeNull();
});

it('passes known read tools with leave read scope and write tools with leave write scope', function (): void {
    $readTool = scopeGuardTool('list_leave_types', OAuthScopeEnum::LeaveRead);
    $writeTool = scopeGuardTool('submit_leave_request', OAuthScopeEnum::LeaveWrite);
    $locator = mock(ServiceProviderInterface::class);
    $locator->expects('getProvidedServices')->twice()->andReturn(['read' => McpToolInterface::class, 'write' => McpToolInterface::class]);
    $locator->expects('get')->twice()->with('read')->andReturn($readTool);
    $locator->expects('get')->twice()->with('write')->andReturn($writeTool);
    $oauth = mock(OAuthFacadeInterface::class);
    $guard = new McpScopeGuard($locator, $oauth);

    expect($guard->check(scopeGuardRequest(['method' => 'tools/call', 'params' => ['name' => 'list_leave_types']]), new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value])))->toBeNull()
        ->and($guard->check(scopeGuardRequest(['method' => 'tools/call', 'params' => ['name' => 'submit_leave_request']]), new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveWrite], [RoleEnum::User->value])))->toBeNull();
});

it('skips oversized valid JSON bodies and non-object params before resolving tools', function (): void {
    $oversizedLocator = mock(ServiceProviderInterface::class);
    $oversizedLocator->expects('getProvidedServices')->never();
    $oversizedGuard = new McpScopeGuard($oversizedLocator, mock(OAuthFacadeInterface::class));
    $principal = new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);
    $oversizedRequest = scopeGuardRequest([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'submit_leave_request', 'arguments' => ['comment' => str_repeat('x', 65537)]],
    ]);

    expect($oversizedGuard->check($oversizedRequest, $principal))->toBeNull();

    $malformedLocator = mock(ServiceProviderInterface::class);
    $malformedLocator->expects('getProvidedServices')->never();
    $malformedGuard = new McpScopeGuard($malformedLocator, mock(OAuthFacadeInterface::class));
    $nonObjectParams = static fn (mixed $params): Request => Request::create('/mcp', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['method' => 'tools/call', 'params' => $params], JSON_THROW_ON_ERROR));

    expect($malformedGuard->check($nonObjectParams('x'), $principal))->toBeNull()
        ->and($malformedGuard->check($nonObjectParams(123), $principal))->toBeNull();
    expect($malformedGuard->check(scopeGuardRequest(['method' => 'tools/call', 'params' => ['name' => 123]]), $principal))->toBeNull();

    $underLimitLocator = mock(ServiceProviderInterface::class);
    $underLimitLocator->expects('getProvidedServices')->once()->andReturn(['submit' => McpToolInterface::class]);
    $underLimitLocator->expects('get')->with('submit')->once()->andReturn(scopeGuardTool('submit_leave_request', OAuthScopeEnum::LeaveWrite));
    $oauth = mock(OAuthFacadeInterface::class);
    $oauth->expects('getServerMetadata')->once()->andReturn(scopeGuardMetadata());
    $underLimitGuard = new McpScopeGuard($underLimitLocator, $oauth);

    expect($underLimitGuard->check(scopeGuardRequest(['method' => 'tools/call', 'params' => ['name' => 'submit_leave_request']]), $principal)?->getStatusCode())->toBe(403);
});
