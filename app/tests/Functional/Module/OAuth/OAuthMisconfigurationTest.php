<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;

it('answers 503 server_error for a misconfigured token endpoint', function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->request('POST', '/oauth/token', [], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(503)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('server_error');
});

it('answers 503 server_error for a misconfigured revocation endpoint', function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('http://localhost', 'prod'));
    $client->request('POST', '/oauth/revoke', [], server: ['REMOTE_ADDR' => uniqueTestIp()]);

    expect($client->getResponse()->getStatusCode())->toBe(503)
        ->and(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('server_error');
});
