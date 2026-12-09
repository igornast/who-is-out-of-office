<?php

declare(strict_types=1);

namespace App\Module\Mcp\Tool;

use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use Mcp\Schema\ToolAnnotations;

class ListLeaveTypesTool implements McpToolInterface
{
    public function __construct(
        private readonly McpToolAccessPolicy $policy,
        private readonly McpPrincipalProvider $principalProvider,
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
    ) {
    }

    public function name(): string
    {
        return 'list_leave_types';
    }

    public function titleKey(): string
    {
        return 'mcp.tool.list_leave_types.title';
    }

    public function descriptionKey(): string
    {
        return 'mcp.tool.list_leave_types.description';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(readOnlyHint: true, openWorldHint: false);
    }

    public function requiredScope(): OAuthScopeEnum
    {
        return OAuthScopeEnum::LeaveRead;
    }

    public function requiredRole(): RoleEnum
    {
        return RoleEnum::User;
    }

    /** @return array<string, mixed> */
    public function __invoke(): array
    {
        $principal = $this->principalProvider->current();
        $this->policy->assertCanCall($principal, $this);

        return ['leaveTypes' => array_map(static fn ($type): array => ['id' => $type->id->toString(), 'name' => $type->name, 'affectsBalance' => $type->isAffectingBalance], $this->leaveRequestFacade->getAllLeaveTypes())];
    }
}
