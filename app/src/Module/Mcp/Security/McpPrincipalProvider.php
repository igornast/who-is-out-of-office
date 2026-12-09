<?php

declare(strict_types=1);

namespace App\Module\Mcp\Security;

use App\Module\Mcp\DTO\McpPrincipalDTO;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class McpPrincipalProvider
{
    public function __construct(private readonly TokenStorageInterface $tokenStorage)
    {
    }

    public function current(): McpPrincipalDTO
    {
        $token = $this->tokenStorage->getToken();
        $principal = null !== $token && $token->hasAttribute('mcp_principal') ? $token->getAttribute('mcp_principal') : null;
        if (!$principal instanceof McpPrincipalDTO) {
            throw new \LogicException('MCP principal is not available.');
        }

        return $principal;
    }
}
