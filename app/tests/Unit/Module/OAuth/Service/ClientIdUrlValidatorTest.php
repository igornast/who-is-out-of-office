<?php

declare(strict_types=1);

use App\Module\OAuth\Service\ClientIdUrlValidator;
use App\Module\OAuth\Service\OAuthServerConfig;

beforeEach(function (): void {
    $this->validator = new ClientIdUrlValidator(new OAuthServerConfig('https://whoisooo.test', 'test'));
});

it('accepts valid CIMD URLs', function (string $clientId): void {
    expect($this->validator->isMetadataDocumentUrl($clientId))->toBeTrue();
})->with([
    'https://claude.ai/oauth/claude-code-client-metadata',
    'https://client.example/a/b.json',
]);

it('rejects invalid CIMD URLs', function (string $clientId): void {
    expect($this->validator->isMetadataDocumentUrl($clientId))->toBeFalse();
})->with([
    'http://client.example/m',
    'https://client.example',
    'https://client.example/',
    'https://client.example/a/../m',
    'https://client.example/./m',
    'https://client.example/a/%2E%2E/m',
    'https://client.example/m?x=1',
    'https://client.example/m#f',
    'https://user@client.example/m',
    'https://client.example:8443/m',
    'https://client.example:443/m',
    'https://client.example:/m',
    'https://1.1.1.1/m',
    'https://127.1/m',
    'https://2130706433/m',
    'https://[2606:4700::1111]/m',
    'https://cliеnt.example/m',
    'https://client.example/mé',
    'https://whoisooo.test/m',
    'https://WHOISOOO.test/m',
    'https://whoisooo.test./m',
    'https://localhost/m',
    'https://client.example/a b',
    'https://client.example/a\\b',
    str_repeat('a', 256),
    'client-id',
    '',
]);
