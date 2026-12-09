<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Module\Mcp\Service\McpToolErrorMapper;
use App\Module\Mcp\Tool\WithdrawLeaveRequestTool;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;
use App\Shared\Exception\LeaveRequestWithdrawalRejectedException;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use Symfony\Contracts\Translation\TranslatorInterface;

function withdrawToolPrincipal(): McpPrincipalDTO
{
    return new McpPrincipalDTO('AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', 'client', 'grant', [OAuthScopeEnum::LeaveWrite], [RoleEnum::User->value]);
}

it('withdraws with the principal as actor and MCP source', function (): void {
    $principal = withdrawToolPrincipal();
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(WithdrawLeaveRequestTool::class));
    $exception = new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotFound);
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('withdraw')->once()->withArgs(fn (WithdrawLeaveRequestCommand $command): bool => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' === $command->actorUserId && BalanceLedgerSourceEnum::Mcp === $command->source)->andThrow($exception);
    $mapped = new Mcp\Server\Exception\ToolCallException('not found');
    $mapper = mock(McpToolErrorMapper::class);
    $mapper->expects('toToolCallException')->once()->with($exception)->andReturn($mapped);
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.tool.withdraw_leave_request.input.leaveRequestId', [], 'mcp')->andReturn('Request id description.');
    $tool = new WithdrawLeaveRequestTool($policy, $provider, $facade, $mapper, $translator, mock(McpLeaveRequestPresenter::class));
    $schema = $tool->inputSchema();

    expect(fn () => $tool('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'))->toThrow(Mcp\Server\Exception\ToolCallException::class, 'not found')
        ->and(array_values(array_filter(array_keys((array) $schema['properties']), static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and(array_values(array_filter($schema['required'] ?? [], static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and($schema['properties']['leaveRequestId']['description'])->toBe('Request id description.');
});

it('rejects an invalid request id without calling the facade', function (): void {
    $principal = withdrawToolPrincipal();
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(WithdrawLeaveRequestTool::class));
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('withdraw')->never();
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.error.invalid_id', [], 'mcp')->andReturn('Invalid.');
    $tool = new WithdrawLeaveRequestTool($policy, $provider, $facade, mock(McpToolErrorMapper::class), $translator, mock(McpLeaveRequestPresenter::class));

    expect(fn () => $tool('nope'))->toThrow(Mcp\Server\Exception\ToolCallException::class, 'Invalid.');
});
