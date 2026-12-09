<?php

declare(strict_types=1);

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\ClientMetadataValidator;
use App\Module\OAuth\Service\RedirectUriValidator;

it('accepts valid client metadata', function (): void {
    $result = (new ClientMetadataValidator(new RedirectUriValidator()))->validate([
        'client_name' => 'Client',
        'redirect_uris' => ['https://example.test/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ]);

    expect($result->clientName)->toBe('Client')
        ->and($result->redirectUris)->toBe(['https://example.test/callback']);
});

it('rejects each invalid client metadata rule', function (array $input, string $error): void {
    try {
        (new ClientMetadataValidator(new RedirectUriValidator()))->validate($input);
    } catch (OAuthErrorException $exception) {
        expect($exception->error)->toBe($error);

        return;
    }

    throw new RuntimeException('Expected metadata validation to fail.');
})->with([
    [['client_name' => '', 'redirect_uris' => ['https://example.test/callback']], 'invalid_client_metadata'],
    [['client_name' => "a\xFFb", 'redirect_uris' => ['https://example.test/callback']], 'invalid_client_metadata'],
    [['client_name' => str_repeat('a', 101), 'redirect_uris' => ['https://example.test/callback']], 'invalid_client_metadata'],
    [['client_name' => "a\u{0001}b", 'redirect_uris' => ['https://example.test/callback']], 'invalid_client_metadata'],
    [['client_name' => "a\u{202E}b", 'redirect_uris' => ['https://example.test/callback']], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => []], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => array_map(static fn (int $index): string => 'https://example.test/cb'.$index, range(1, 11))], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://example.test/cb', 'https://example.test/cb']], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['ftp://example.test/cb']], 'invalid_redirect_uri'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://'.str_repeat('a', 2041).'.test/cb']], 'invalid_redirect_uri'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://'.str_repeat('a', 2049 - strlen('https://') - strlen('.test/cb')).'.test/cb']], 'invalid_redirect_uri'],
    [['client_name' => 'Client', 'redirect_uris' => (object) ['uri' => 'https://example.test/cb']], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => [123]], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://example.test/callback'], 'token_endpoint_auth_method' => null], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://example.test/callback'], 'token_endpoint_auth_method' => 'client_secret_basic'], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://example.test/callback'], 'grant_types' => ['code']], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://example.test/callback'], 'response_types' => 'code'], 'invalid_client_metadata'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://example.test/callback'], 'response_types' => ['token']], 'invalid_client_metadata'],
]);

it('accepts a client name of exactly 100 characters', function (): void {
    expect((new ClientMetadataValidator(new RedirectUriValidator()))->validate([
        'client_name' => str_repeat('a', 100),
        'redirect_uris' => ['https://example.test/callback'],
    ])->clientName)->toHaveLength(100);
});

it('accepts exactly 10 redirect URIs', function (): void {
    expect((new ClientMetadataValidator(new RedirectUriValidator()))->validate([
        'client_name' => 'Client',
        'redirect_uris' => array_map(static fn (int $index): string => 'https://example.test/cb'.$index, range(1, 10)),
    ])->redirectUris)->toHaveCount(10);
});

it('ignores unknown metadata keys and grant or response values', function (): void {
    $result = (new ClientMetadataValidator(new RedirectUriValidator()))->validate([
        'client_name' => 'Client',
        'redirect_uris' => ['https://example.test/callback'],
        'grant_types' => ['authorization_code', 'unknown'],
        'response_types' => ['code', 'unknown'],
        'unknown' => 'ignored',
    ]);

    expect($result->clientName)->toBe('Client');
});

it('rejects forbidden shared secrets', function (string $field, mixed $value): void {
    expect(fn () => (new ClientMetadataValidator(new RedirectUriValidator()))->validate([
        'client_name' => 'Client',
        'redirect_uris' => ['https://example.test/callback'],
        $field => $value,
    ]))->toThrow(OAuthErrorException::class, 'Only public clients are supported.');
})->with([
    ['client_secret', 'secret'],
    ['client_secret_expires_at', 123],
    ['token_endpoint_auth_method', 'client_secret_basic'],
    ['token_endpoint_auth_method', 'client_secret_post'],
    ['token_endpoint_auth_method', 'client_secret_jwt'],
    ['token_endpoint_auth_method', 'private_key_jwt'],
]);

it('accepts a redirect URI of exactly 2048 bytes', function (): void {
    $uri = 'https://example.test/'.str_repeat('a', 2048 - strlen('https://example.test/'));

    expect(strlen($uri))->toBe(2048)
        ->and((new ClientMetadataValidator(new RedirectUriValidator()))->validate([
            'client_name' => 'Client',
            'redirect_uris' => [$uri],
        ])->redirectUris)->toBe([$uri]);
});
