<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Tool\GetLeaveBalanceTool;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\DTO\UserDTO;
use App\Shared\Facade\UserFacadeInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

it('authorizes and looks up balance by the normalized principal id with an empty schema', function (): void {
    $principal = new McpPrincipalDTO('AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(GetLeaveBalanceTool::class));
    $users = mock(UserFacadeInterface::class);
    $users->expects('getUser')->once()->with('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')->andReturn(null);
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.error.forbidden', [], 'mcp')->andReturn('Forbidden.');
    $tool = new GetLeaveBalanceTool($policy, $provider, $users, $translator);
    $schema = $tool->inputSchema();

    expect(fn () => $tool())->toThrow(Mcp\Server\Exception\ToolCallException::class, 'Forbidden.')
        ->and($schema['properties'])->toBeInstanceOf(stdClass::class)
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and(array_values(array_filter(array_keys((array) $schema['properties']), static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and(array_values(array_filter($schema['required'] ?? [], static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty();
});

it('returns all balance fields for the authorized principal', function (): void {
    $principal = new McpPrincipalDTO('AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(GetLeaveBalanceTool::class));
    $user = new UserDTO(
        id: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        firstName: 'John',
        lastName: 'Doe',
        email: 'john@example.test',
        roles: [],
        workingDays: [],
        annualLeaveAllowance: 24,
        currentLeaveBalance: 17,
        isActive: true,
        createdAt: new DateTimeImmutable('2026-01-01'),
        absenceBalanceResetDay: new DateTimeImmutable('2027-01-01'),
    );
    $users = mock(UserFacadeInterface::class);
    $users->expects('getUser')->once()->with('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')->andReturn($user);
    $tool = new GetLeaveBalanceTool($policy, $provider, $users, mock(TranslatorInterface::class));

    expect($tool())->toBe([
        'currentBalanceDays' => 17,
        'annualAllowanceDays' => 24,
        'balanceResetDate' => '2027-01-01',
    ]);
});
