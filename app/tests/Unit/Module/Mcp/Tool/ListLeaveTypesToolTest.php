<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Tool\ListLeaveTypesTool;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;

it('authorizes and lists types without a user property or input', function (): void {
    $principal = new McpPrincipalDTO('AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]);
    $provider = mock(McpPrincipalProvider::class);
    $provider->expects('current')->once()->andReturn($principal);
    $policy = mock(McpToolAccessPolicy::class);
    $policy->expects('assertCanCall')->once()->with($principal, Mockery::type(ListLeaveTypesTool::class));
    $facade = mock(LeaveRequestFacadeInterface::class);
    $facade->expects('getAllLeaveTypes')->once()->andReturn([]);
    $tool = new ListLeaveTypesTool($policy, $provider, $facade);
    $schema = $tool->inputSchema();

    expect($tool())->toBe(['leaveTypes' => []])
        ->and($schema['properties'])->toBeInstanceOf(stdClass::class)
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and(array_values(array_filter(array_keys((array) $schema['properties']), static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty()
        ->and(array_values(array_filter($schema['required'] ?? [], static fn (string $key): bool => 1 === preg_match('/user/i', $key))))->toBeEmpty();
});
