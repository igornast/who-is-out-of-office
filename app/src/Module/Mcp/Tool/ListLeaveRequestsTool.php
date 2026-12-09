<?php

declare(strict_types=1);

namespace App\Module\Mcp\Tool;

use App\Module\Mcp\Security\McpPrincipalProvider;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

class ListLeaveRequestsTool implements McpToolInterface
{
    public function __construct(
        private readonly McpToolAccessPolicy $policy,
        private readonly McpPrincipalProvider $principalProvider,
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly TranslatorInterface $translator,
        private readonly McpLeaveRequestPresenter $presenter,
    ) {
    }

    public function name(): string
    {
        return 'list_leave_requests';
    }

    public function titleKey(): string
    {
        return 'mcp.tool.list_leave_requests.title';
    }

    public function descriptionKey(): string
    {
        return 'mcp.tool.list_leave_requests.description';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => [
                    'type' => 'array',
                    'description' => $this->translator->trans('mcp.tool.list_leave_requests.input.status', [], 'mcp'),
                    'items' => [
                        'type' => 'string',
                        'enum' => $this->statusValues(),
                    ],
                ],
            ],
            'additionalProperties' => false,
        ];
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

    /** @param list<string>|null $status
     * @return array<string, mixed>
     */
    public function __invoke(?array $status = null): array
    {
        $principal = $this->principalProvider->current();
        $this->policy->assertCanCall($principal, $this);
        $statuses = null;
        if (null !== $status) {
            $statuses = [];
            foreach ($status as $value) {
                $statusEnum = LeaveRequestStatusEnum::tryFrom($value);
                if (!$statusEnum instanceof LeaveRequestStatusEnum) {
                    throw new ToolCallException($this->translator->trans('mcp.error.invalid_status', ['%status%' => $value, '%statuses%' => implode(', ', $this->statusValues())], 'mcp'));
                }
                $statuses[] = $statusEnum;
            }
        }
        $requests = $this->leaveRequestFacade->getLeaveRequestsForUser($this->userId($principal->userId), $statuses);

        return ['leaveRequests' => array_map($this->presenter->present(...), $requests)];
    }

    private function userId(string $id): string
    {
        return Uuid::fromString($id)->toString();
    }

    /** @return list<string> */
    private function statusValues(): array
    {
        return array_column(LeaveRequestStatusEnum::cases(), 'value');
    }
}
