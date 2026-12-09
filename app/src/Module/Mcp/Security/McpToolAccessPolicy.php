<?php

declare(strict_types=1);

namespace App\Module\Mcp\Security;

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Tool\McpToolInterface;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Contracts\Translation\TranslatorInterface;

class McpToolAccessPolicy
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function assertCanCall(McpPrincipalDTO $principal, McpToolInterface $tool): void
    {
        if (!$principal->hasScope($tool->requiredScope()) || !in_array($tool->requiredRole()->value, $principal->roles, true)) {
            throw new ToolCallException($this->translator->trans('mcp.error.forbidden', [], 'mcp'));
        }
    }
}
