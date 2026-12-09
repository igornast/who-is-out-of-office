<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
});

it('returns protected resource metadata from both URLs', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);

    foreach (['/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-protected-resource'] as $path) {
        $client->request('GET', $path);
        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('*')
            ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR))->toMatchArray([
                'resource' => 'https://whoisooo.test/mcp',
                'authorization_servers' => ['https://whoisooo.test'],
                'scopes_supported' => ['leave:read', 'leave:write'],
                'bearer_methods_supported' => ['header'],
                'resource_name' => "Who's OOO",
            ]);
    }
});

it('answers protected resource metadata OPTIONS with CORS', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('OPTIONS', '/.well-known/oauth-protected-resource/mcp');

    expect($client->getResponse()->getStatusCode())->toBe(204)
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});
