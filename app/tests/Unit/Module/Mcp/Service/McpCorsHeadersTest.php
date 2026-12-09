<?php

declare(strict_types=1);

use App\Module\Mcp\Service\McpCorsHeaders;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

it('defines the MCP CORS exposed headers', function (): void {
    expect(McpCorsHeaders::EXPOSE_HEADERS)->toBe('WWW-Authenticate, Mcp-Session-Id, MCP-Protocol-Version, Retry-After');
});

it('echoes a same-origin request origin', function (): void {
    $request = Request::create('https://whoisooo.test/mcp', 'POST', server: ['HTTP_ORIGIN' => 'https://whoisooo.test']);
    $response = new McpCorsHeaders()->add($request, new Response());

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://whoisooo.test');
    expect($response->headers->get('Vary'))->toBe('Origin');
});

it('omits ACAO for a foreign origin', function (): void {
    $request = Request::create('https://whoisooo.test/mcp', 'POST', server: ['HTTP_ORIGIN' => 'https://evil.example']);
    $response = new McpCorsHeaders()->add($request, new Response());

    expect($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($response->headers->get('Vary'))->toBe('Origin');
});
