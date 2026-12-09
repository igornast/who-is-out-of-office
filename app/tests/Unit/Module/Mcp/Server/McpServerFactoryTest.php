<?php

declare(strict_types=1);

use App\Module\Mcp\Server\McpServerFactory;
use App\Module\Mcp\Tool\McpToolInterface;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Enum\RoleEnum;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

it('registers every tagged tool with its translated metadata and schema', function (): void {
    $tool = new class () implements McpToolInterface {
        public function name(): string
        {
            return 'stub_tool';
        }

        public function descriptionKey(): string
        {
            return 'mcp.tool.stub';
        }

        public function titleKey(): string
        {
            return 'mcp.tool.stub.title';
        }

        public function inputSchema(): array
        {
            return ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]];
        }

        public function annotations(): ToolAnnotations
        {
            return new ToolAnnotations(readOnlyHint: true);
        }

        public function requiredScope(): OAuthScopeEnum
        {
            return OAuthScopeEnum::LeaveRead;
        }

        public function requiredRole(): RoleEnum
        {
            return RoleEnum::User;
        }

        public function __invoke(array $value = []): array
        {
            return $value;
        }
    };
    $locator = mock(ServiceProviderInterface::class);
    $locator->expects('getProvidedServices')->andReturn([$tool::class => McpToolInterface::class]);
    $locator->expects('get')->with($tool::class)->andReturn($tool);
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->with('mcp.server.description', [], 'mcp')->andReturn('Server description.');
    $translator->expects('trans')->with('mcp.server.title', [], 'mcp')->andReturn('Server title.');
    $translator->expects('trans')->with('mcp.server.instructions', [], 'mcp')->andReturn('Server instructions.');
    $translator->expects('trans')->with('mcp.tool.stub.title', [], 'mcp')->andReturn('Stub title');
    $translator->expects('trans')->with('mcp.tool.stub', [], 'mcp')->andReturn('Translated stub');

    $server = new McpServerFactory($locator, $translator, new NullLogger())->create();

    expect($server)->toBeInstanceOf(Server::class);

    $factory = new HttpFactory();
    $request = $factory->createServerRequest('POST', 'https://whoisooo.test/mcp')
        ->withHeader('Host', 'whoisooo.test')
        ->withHeader('Mcp-Protocol-Version', '2026-07-28')
        ->withHeader('Mcp-Method', 'tools/list')
        ->withHeader('Accept', 'application/json, text/event-stream')
        ->withBody($factory->createStream(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
            ]],
        ], JSON_THROW_ON_ERROR)));
    $response = new StreamableHttpTransport($request, $factory, $factory, new NullLogger(), [new DnsRebindingProtectionMiddleware(['whoisooo.test'])]);
    $body = json_decode($server->run($response)->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
    expect($body['result']['tools'])->toBeArray();
    $listedTool = $body['result']['tools'][0];

    expect($body['result']['tools'])->toHaveCount(1)
        ->and($listedTool['name'])->toBe('stub_tool')
        ->and($listedTool['title'])->toBe('Stub title')
        ->and($listedTool['description'])->toBe('Translated stub')
        ->and($listedTool['inputSchema'])->toBe(['type' => 'object', 'properties' => ['value' => ['type' => 'string']]])
        ->and($listedTool['annotations'])->toBe(['readOnlyHint' => true]);
});

it('skips tagged services that are not MCP tools', function (): void {
    $locator = mock(ServiceProviderInterface::class);
    $locator->expects('getProvidedServices')->andReturn(['not_a_tool' => McpToolInterface::class]);
    $locator->expects('get')->with('not_a_tool')->andReturn(new stdClass());
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->with('mcp.server.description', [], 'mcp')->andReturn('Server description.');
    $translator->expects('trans')->with('mcp.server.title', [], 'mcp')->andReturn('Server title.');
    $translator->expects('trans')->with('mcp.server.instructions', [], 'mcp')->andReturn('Server instructions.');

    expect((new McpServerFactory($locator, $translator, new NullLogger()))->create())->toBeInstanceOf(Server::class);
});
