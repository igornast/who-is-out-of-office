<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
});

it('answers 503 for an unauthenticated MCP request when OAuth is misconfigured', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json']);

    expect($client->getResponse()->getStatusCode())->toBe(503)
        ->and($client->getResponse()->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate');
});

it('answers 503 for an unknown MCP bearer token when OAuth is misconfigured', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer unknown', 'CONTENT_TYPE' => 'application/json']);

    expect($client->getResponse()->getStatusCode())->toBe(503)
        ->and($client->getResponse()->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate');
});

it('answers 503 with wildcard CORS for both protected resource metadata URLs when OAuth is misconfigured', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->disableReboot();

    foreach (['/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-protected-resource'] as $path) {
        $client->request('GET', $path);

        expect($client->getResponse()->getStatusCode())->toBe(503)
            ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('*');
    }
});
