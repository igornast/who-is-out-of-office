<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Service\McpDateParser;
use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Module\Mcp\Service\McpToolErrorMapper;
use App\Module\Mcp\Tool\SubmitLeaveRequestTool;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use Symfony\Contracts\Translation\TranslatorInterface;

function submitToolPrincipal(): McpPrincipalDTO
{
    return new McpPrincipalDTO('AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', 'client', 'grant', [OAuthScopeEnum::LeaveWrite], [RoleEnum::User->value]);
}

it('rejects an invalid leave type id without calling the facade', function (): void {
    $principal = submitToolPrincipal();
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(SubmitLeaveRequestTool::class));
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('submit')->never();
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.tool.submit_leave_request.input.leaveTypeId', [], 'mcp')->andReturn('Leave type description.');
    $translator->expects('trans')->once()->with('mcp.tool.submit_leave_request.input.startDate', [], 'mcp')->andReturn('Start description.');
    $translator->expects('trans')->once()->with('mcp.tool.submit_leave_request.input.endDate', [], 'mcp')->andReturn('End description.');
    $translator->expects('trans')->once()->with('mcp.error.invalid_id', [], 'mcp')->andReturn('Invalid.');

    $tool = new SubmitLeaveRequestTool($policy, $provider, $facade, mock(McpDateParser::class), mock(McpToolErrorMapper::class), $translator, mock(McpLeaveRequestPresenter::class));
    $schema = $tool->inputSchema();

    expect(fn () => $tool('not-a-uuid', '2026-06-15', '2026-06-16'))->toThrow(Mcp\Server\Exception\ToolCallException::class, 'Invalid.')
        ->and(array_values(array_filter(array_keys((array) $schema['properties']), static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and(array_values(array_filter($schema['required'] ?? [], static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and($schema['properties']['leaveTypeId']['description'])->toBe('Leave type description.')
        ->and($schema['properties']['startDate']['description'])->toBe('Start description.')
        ->and($schema['properties']['endDate']['description'])->toBe('End description.');
});

it('submits with the principal and MCP source and maps facade violations', function (): void {
    $principal = submitToolPrincipal();
    $start = new DateTimeImmutable('2026-06-15');
    $end = new DateTimeImmutable('2026-06-16');
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(SubmitLeaveRequestTool::class));
    $dateParser = mock(McpDateParser::class);
    $dateParser->expects('parse')->once()->with('2026-06-15')->andReturn($start);
    $dateParser->expects('parse')->once()->with('2026-06-16')->andReturn($end);
    $exception = new RuntimeException('rejected');
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('submit')->once()->withArgs(fn (SubmitLeaveRequestCommand $command): bool => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' === $command->userId && BalanceLedgerSourceEnum::Mcp === $command->source)->andThrow($exception);
    $mapped = new Mcp\Server\Exception\ToolCallException('mapped');
    $mapper = mock(McpToolErrorMapper::class);
    $mapper->expects('toToolCallException')->once()->with($exception)->andReturn($mapped);

    $tool = new SubmitLeaveRequestTool($policy, $provider, $facade, $dateParser, $mapper, mock(TranslatorInterface::class), mock(McpLeaveRequestPresenter::class));

    expect(fn () => $tool('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', '2026-06-15', '2026-06-16'))->toThrow(Mcp\Server\Exception\ToolCallException::class, 'mapped');
});
