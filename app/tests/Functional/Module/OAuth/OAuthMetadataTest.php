<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;
use Psr\Log\LoggerInterface;

it('serves authorization server metadata with PKCE and CORS', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/.well-known/oauth-authorization-server');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('max-age=3600')->toContain('public')
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR))->toBe([
            'issuer' => 'https://whoisooo.test',
            'authorization_endpoint' => 'https://whoisooo.test/oauth/authorize',
            'token_endpoint' => 'https://whoisooo.test/oauth/token',
            'revocation_endpoint' => 'https://whoisooo.test/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['leave:read', 'leave:write'],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => true,
        ]);
});

it('answers metadata preflight with CORS', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test']);
    $client->request('OPTIONS', '/.well-known/oauth-authorization-server');

    expect($client->getResponse()->getStatusCode())->toBe(204)
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Headers'))->toContain('MCP-Protocol-Version');
});

it('answers 503 when the OAuth server configuration is unusable', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test']);
    $logger = mock(LoggerInterface::class);
    $logger->expects('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, '[OAUTH][CONFIG]') && isset($context['exception']));
    self::getContainer()->set(LoggerInterface::class, $logger);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->request('GET', '/.well-known/oauth-authorization-server');

    expect($client->getResponse()->getStatusCode())->toBe(503)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR))->toBe([
            'error' => 'server_error',
            'error_description' => 'OAuth server is unavailable.',
        ])
        ->and($client->getResponse()->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});
