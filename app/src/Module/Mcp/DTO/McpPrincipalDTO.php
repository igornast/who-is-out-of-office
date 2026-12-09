<?php

declare(strict_types=1);

namespace App\Module\Mcp\DTO;

use App\Shared\Enum\OAuthScopeEnum;

class McpPrincipalDTO
{
    /**
     * @param list<OAuthScopeEnum> $scopes
     * @param array<string>        $roles
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $clientId,
        public readonly string $grantId,
        public readonly array $scopes,
        public readonly array $roles,
    ) {
    }

    public function hasScope(OAuthScopeEnum $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
