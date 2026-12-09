<?php

declare(strict_types=1);

namespace App\Module\Mcp\Tool;

use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Service\McpDateParser;
use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Module\Mcp\Service\McpToolErrorMapper;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

class SubmitLeaveRequestTool implements McpToolInterface
{
    public function __construct(
        private readonly McpToolAccessPolicy $policy,
        private readonly McpPrincipalProvider $principalProvider,
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly McpDateParser $dateParser,
        private readonly McpToolErrorMapper $errorMapper,
        private readonly TranslatorInterface $translator,
        private readonly McpLeaveRequestPresenter $presenter,
    ) {
    }

    public function name(): string
    {
        return 'submit_leave_request';
    }

    public function titleKey(): string
    {
        return 'mcp.tool.submit_leave_request.title';
    }

    public function descriptionKey(): string
    {
        return 'mcp.tool.submit_leave_request.description';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'leaveTypeId' => [
                    'type' => 'string',
                    'description' => $this->translator->trans('mcp.tool.submit_leave_request.input.leaveTypeId', [], 'mcp'),
                ],
                'startDate' => [
                    'type' => 'string',
                    'description' => $this->translator->trans('mcp.tool.submit_leave_request.input.startDate', [], 'mcp'),
                ],
                'endDate' => [
                    'type' => 'string',
                    'description' => $this->translator->trans('mcp.tool.submit_leave_request.input.endDate', [], 'mcp'),
                ],
            ],
            'required' => ['leaveTypeId', 'startDate', 'endDate'],
            'additionalProperties' => false,
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false);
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
    public function __invoke(string $leaveTypeId, string $startDate, string $endDate): array
    {
        $principal = $this->principalProvider->current();
        $this->policy->assertCanCall($principal, $this);
        if (!Uuid::isValid($leaveTypeId)) {
            throw new ToolCallException($this->translator->trans('mcp.error.invalid_id', [], 'mcp'));
        }
        $start = $this->dateParser->parse($startDate);
        $end = $this->dateParser->parse($endDate);
        if (!$start instanceof \DateTimeImmutable || !$end instanceof \DateTimeImmutable) {
            $bounds = $this->dateParser->bounds();
            throw new ToolCallException($this->translator->trans('mcp.error.invalid_date', ['%from%' => $bounds['from']->format('Y-m-d'), '%to%' => $bounds['to']->format('Y-m-d')], 'mcp'));
        }
        try {
            $request = $this->leaveRequestFacade->submit(new SubmitLeaveRequestCommand(
                userId: Uuid::fromString($principal->userId)->toString(),
                leaveTypeId: Uuid::fromString($leaveTypeId)->toString(),
                startDate: $start,
                endDate: $end,
                source: BalanceLedgerSourceEnum::Mcp,
            ));
        } catch (\Throwable $exception) {
            throw $this->errorMapper->toToolCallException($exception);
        }

        return $this->presenter->present($request);
    }
}
