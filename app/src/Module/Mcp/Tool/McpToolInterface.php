<?php

declare(strict_types=1);

namespace App\Module\Mcp\Tool;

use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('app.mcp_tool')]
interface McpToolInterface
{
    public function name(): string;

    public function titleKey(): string;

    public function descriptionKey(): string;

    /** @return array<string, mixed> */
    public function inputSchema(): array;

    public function annotations(): ToolAnnotations;

    public function requiredScope(): OAuthScopeEnum;

    public function requiredRole(): RoleEnum;
}
