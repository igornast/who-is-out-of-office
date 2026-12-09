<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpToolAccessPolicy;
use App\Module\Mcp\Tool\McpToolInterface;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Contracts\Translation\TranslatorInterface;

function policyTool(OAuthScopeEnum $scope = OAuthScopeEnum::LeaveRead, RoleEnum $role = RoleEnum::User): McpToolInterface
{
    return new class ($scope, $role) implements McpToolInterface {
        public function __construct(private OAuthScopeEnum $scope, private RoleEnum $role)
        {
        }

        public function name(): string
        {
            return 'stub';
        }

        public function descriptionKey(): string
        {
            return 'stub';
        }

        public function titleKey(): string
        {
            return 'stub.title';
        }

        public function inputSchema(): array
        {
            return ['type' => 'object', 'properties' => new stdClass()];
        }

        public function annotations(): ToolAnnotations
        {
            return new ToolAnnotations();
        }

        public function requiredScope(): OAuthScopeEnum
        {
            return $this->scope;
        }

        public function requiredRole(): RoleEnum
        {
            return $this->role;
        }
    };
}

it('rejects a principal missing the required role or scope', function (): void {
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->twice()->with('mcp.error.forbidden', [], 'mcp')->andReturn('Forbidden.');
    $policy = new McpToolAccessPolicy($translator);

    expect(fn () => $policy->assertCanCall(new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], []), policyTool()))
        ->toThrow(ToolCallException::class, 'Forbidden.');

    expect(fn () => $policy->assertCanCall(new McpPrincipalDTO('user', 'client', 'grant', [], [RoleEnum::User->value]), policyTool()))
        ->toThrow(ToolCallException::class, 'Forbidden.');
});

it('allows a principal with the required role and scope', function (): void {
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->never();
    $policy = new McpToolAccessPolicy($translator);

    expect(fn () => $policy->assertCanCall(
        new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]),
        policyTool(),
    ))->not->toThrow(ToolCallException::class);
});

it('rejects a principal with a non-matching role even when roles are present', function (): void {
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with('mcp.error.forbidden', [], 'mcp')->andReturn('Forbidden.');

    expect(fn () => new McpToolAccessPolicy($translator)->assertCanCall(
        new McpPrincipalDTO('user', 'client', 'grant', [OAuthScopeEnum::LeaveRead], [RoleEnum::User->value]),
        policyTool(OAuthScopeEnum::LeaveRead, RoleEnum::Admin),
    ))->toThrow(ToolCallException::class, 'Forbidden.');
});
