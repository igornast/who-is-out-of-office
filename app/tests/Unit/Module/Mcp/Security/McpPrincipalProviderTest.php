<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpPrincipalProvider;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

it('returns the MCP principal attribute from the token', function (): void {
    $principal = new McpPrincipalDTO('user', 'client', 'grant', [], []);
    $token = new PostAuthenticationToken(new InMemoryUser('owner@example.com', null, ['ROLE_USER']), 'mcp', ['ROLE_USER']);
    $token->setAttribute('mcp_principal', $principal);
    $storage = mock(TokenStorageInterface::class);
    $storage->expects('getToken')->andReturn($token);

    expect((new McpPrincipalProvider($storage))->current())->toBe($principal);
});

it('throws a LogicException when the MCP principal attribute is missing', function (): void {
    $token = new PostAuthenticationToken(new InMemoryUser('owner@example.com', null), 'mcp', []);
    $storage = mock(TokenStorageInterface::class);
    $storage->expects('getToken')->andReturn($token);

    expect(fn () => (new McpPrincipalProvider($storage))->current())->toThrow(LogicException::class, 'MCP principal is not available.');
});

it('throws a LogicException when the token is missing', function (): void {
    $storage = mock(TokenStorageInterface::class);
    $storage->expects('getToken')->andReturnNull();

    expect(fn () => (new McpPrincipalProvider($storage))->current())->toThrow(LogicException::class, 'MCP principal is not available.');
});

it('throws a LogicException when the MCP principal attribute has an invalid value', function (): void {
    $token = new PostAuthenticationToken(new InMemoryUser('owner@example.com', null), 'mcp', []);
    $token->setAttribute('mcp_principal', 'invalid');
    $storage = mock(TokenStorageInterface::class);
    $storage->expects('getToken')->andReturn($token);

    expect(fn () => (new McpPrincipalProvider($storage))->current())->toThrow(LogicException::class, 'MCP principal is not available.');
});
