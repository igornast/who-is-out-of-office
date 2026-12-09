<?php

declare(strict_types=1);

namespace App\Module\Mcp\Tool;

use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\UserFacadeInterface;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

class GetLeaveBalanceTool implements McpToolInterface
{
    public function __construct(
        private readonly McpToolAccessPolicy $policy,
        private readonly McpPrincipalProvider $principalProvider,
        private readonly UserFacadeInterface $userFacade,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function name(): string
    {
        return 'get_leave_balance';
    }

    public function titleKey(): string
    {
        return 'mcp.tool.get_leave_balance.title';
    }

    public function descriptionKey(): string
    {
        return 'mcp.tool.get_leave_balance.description';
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
        $user = $this->userFacade->getUser(Uuid::fromString($principal->userId)->toString());
        if (null === $user) {
            throw new ToolCallException($this->translator->trans('mcp.error.forbidden', [], 'mcp'));
        }

        return ['currentBalanceDays' => $user->currentLeaveBalance, 'annualAllowanceDays' => $user->annualLeaveAllowance, 'balanceResetDate' => $user->absenceBalanceResetDay->format('Y-m-d')];
    }
}
