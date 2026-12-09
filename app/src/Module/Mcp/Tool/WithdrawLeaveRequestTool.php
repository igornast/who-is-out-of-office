<?php

declare(strict_types=1);

namespace App\Module\Mcp\Tool;

use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Service\McpToolErrorMapper;
use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

class WithdrawLeaveRequestTool implements McpToolInterface
{
    public function __construct(
        private readonly McpToolAccessPolicy $policy,
        private readonly McpPrincipalProvider $principalProvider,
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly McpToolErrorMapper $errorMapper,
        private readonly TranslatorInterface $translator,
        private readonly McpLeaveRequestPresenter $presenter,
    ) {
    }

    public function name(): string
    {
        return 'withdraw_leave_request';
    }

    public function titleKey(): string
    {
        return 'mcp.tool.withdraw_leave_request.title';
    }

    public function descriptionKey(): string
    {
        return 'mcp.tool.withdraw_leave_request.description';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'leaveRequestId' => [
                    'type' => 'string',
                    'description' => $this->translator->trans('mcp.tool.withdraw_leave_request.input.leaveRequestId', [], 'mcp'),
                ],
            ],
            'required' => ['leaveRequestId'],
            'additionalProperties' => false,
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false);
    }

    public function requiredScope(): OAuthScopeEnum
    {
        return OAuthScopeEnum::LeaveWrite;
    }

    public function requiredRole(): RoleEnum
    {
        return RoleEnum::User;
    }

    /** @return array<string, mixed> */
    public function __invoke(string $leaveRequestId): array
    {
        $principal = $this->principalProvider->current();
        $this->policy->assertCanCall($principal, $this);
        if (!Uuid::isValid($leaveRequestId)) {
            throw new ToolCallException($this->translator->trans('mcp.error.invalid_id', [], 'mcp'));
        }
        try {
            $request = $this->leaveRequestFacade->withdraw(new WithdrawLeaveRequestCommand(
                leaveRequestId: Uuid::fromString($leaveRequestId)->toString(),
                actorUserId: Uuid::fromString($principal->userId)->toString(),
                source: BalanceLedgerSourceEnum::Mcp,
            ));
        } catch (\Throwable $exception) {
            throw $this->errorMapper->toToolCallException($exception);
        }

        return $this->presenter->present($request);
    }
}
