<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Module\Mcp\Tool\ListLeaveRequestsTool;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

it('authorizes and lists requests for the normalized principal without a user schema property', function (): void {
    $principal = new McpPrincipalDTO('AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(ListLeaveRequestsTool::class));
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('getLeaveRequestsForUser')->once()->with('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', null)->andReturn([]);
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.tool.list_leave_requests.input.status', [], 'mcp')->andReturn('Status description.');

    $tool = new ListLeaveRequestsTool($policy, $provider, $facade, $translator, mock(McpLeaveRequestPresenter::class));
    $schema = $tool->inputSchema();

    expect($tool())->toBe(['leaveRequests' => []])
        ->and(array_values(array_filter(array_keys((array) $schema['properties']), static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and(array_values(array_filter($schema['required'] ?? [], static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and($schema['properties']['status']['description'])->toBe('Status description.')
        ->and($schema['properties']['status']['items']['enum'])->toBe(['pending', 'approved', 'rejected', 'cancelled', 'withdrawn']);
});

it('rejects an unknown status before querying the facade', function (): void {
    $principal = new McpPrincipalDTO('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(ListLeaveRequestsTool::class));
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('getLeaveRequestsForUser')->never();
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.error.invalid_status', ['%status%' => 'unknown', '%statuses%' => 'pending, approved, rejected, cancelled, withdrawn'], 'mcp')->andReturn('Unknown.');
    $tool = new ListLeaveRequestsTool($policy, $provider, $facade, $translator, mock(McpLeaveRequestPresenter::class));

    expect(fn () => $tool(['unknown']))->toThrow(Mcp\Server\Exception\ToolCallException::class, 'Unknown.');
});
