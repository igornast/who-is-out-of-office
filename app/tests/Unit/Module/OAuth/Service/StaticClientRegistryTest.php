<?php

declare(strict_types=1);

use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\ClientMetadataValidator;
use App\Module\OAuth\Service\RedirectUriValidator;
use App\Module\OAuth\Service\StaticClientRegistry;

function staticClientRegistry(): StaticClientRegistry
{
    return new StaticClientRegistry([
        [
            'client_id' => 'whoisooo-test-client',
            'client_name' => 'Test MCP client',
            'redirect_uris' => ['https://client.example/callback', 'http://localhost:5000/callback'],
        ],
    ], new ClientMetadataValidator(new RedirectUriValidator()));
}

it('finds a configured client by its exact client id', function (): void {
    $client = staticClientRegistry()->find('whoisooo-test-client');

    expect($client)->toBeInstanceOf(ValidatedClientMetadataDTO::class)
        ->and($client->clientName)->toBe('Test MCP client')
        ->and($client->redirectUris)->toBe(['https://client.example/callback', 'http://localhost:5000/callback']);
});

it('returns null for an unknown client id and a case variant', function (string $clientId): void {
    expect(staticClientRegistry()->find($clientId))->toBeNull();
})->with(['unknown-client', 'Whoisooo-Test-Client']);

it('rejects map-shaped static client configuration', function (): void {
    expect(fn (): StaticClientRegistry => new StaticClientRegistry([
        'claude' => [
            'client_id' => 'claude-client',
            'client_name' => 'Claude',
            'redirect_uris' => ['https://client.example/callback'],
        ],
    ], new ClientMetadataValidator(new RedirectUriValidator())))
        ->toThrow(InvalidArgumentException::class, 'oauth.static_clients must be a list');
});

it('rejects invalid static client entries', function (mixed $entry, int $index, string $message): void {
    expect(fn (): StaticClientRegistry => new StaticClientRegistry(
        [$entry],
        new ClientMetadataValidator(new RedirectUriValidator()),
    ))
        ->toThrow(InvalidArgumentException::class, sprintf('oauth.static_clients[%d]: %s', $index, $message));
})->with([
    [[], 0, 'client_id must be a string'],
    [['client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be a string'],
    [['client_id' => '', 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    [['client_id' => str_repeat('a', 256), 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    [['client_id' => 'a b', 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    [['client_id' => "a\tb", 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    [['client_id' => 'clïent', 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    [['client_id' => "abc\n", 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    [['client_id' => str_repeat('a', 255)."\n", 'client_name' => 'Client', 'redirect_uris' => ['https://client.example/callback']], 0, 'client_id must be 1 to 255 printable ASCII characters'],
    ['not an array', 0, 'entry must be an array'],
]);

it('rejects a non-string static client id with a specific message', function (): void {
    expect(fn (): StaticClientRegistry => new StaticClientRegistry([
        [
            'client_id' => 12345,
            'client_name' => 'Client',
            'redirect_uris' => ['https://client.example/callback'],
        ],
    ], new ClientMetadataValidator(new RedirectUriValidator())))
        ->toThrow(InvalidArgumentException::class, 'oauth.static_clients[0]: client_id must be a string.');
});

it('reports the index for an invalid static client entry above zero', function (): void {
    expect(fn (): StaticClientRegistry => new StaticClientRegistry([
        [
            'client_id' => 'valid-client',
            'client_name' => 'Valid client',
            'redirect_uris' => ['https://client.example/callback'],
        ],
        'not an array',
    ], new ClientMetadataValidator(new RedirectUriValidator())))
        ->toThrow(InvalidArgumentException::class, 'oauth.static_clients[1]: entry must be an array.');
});

it('wraps real metadata validation errors with the static client entry index', function (array $metadata): void {
    try {
        new StaticClientRegistry([
            [
                'client_id' => 'valid-client',
                'client_name' => 'Valid client',
                'redirect_uris' => ['https://client.example/callback'],
            ],
            $metadata,
        ], new ClientMetadataValidator(new RedirectUriValidator()));
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toContain('oauth.static_clients[1]')
            ->and($exception->getPrevious())->toBeInstanceOf(OAuthErrorException::class);

        return;
    }

    throw new RuntimeException('Expected static client configuration to fail.');
})->with([
    [[
        'client_id' => 'missing-name-client',
        'redirect_uris' => ['https://client.example/callback'],
    ]],
    [[
        'client_id' => 'numeric-name-client',
        'client_name' => 123,
        'redirect_uris' => ['https://client.example/callback'],
    ]],
    [[
        'client_id' => 'evil-redirect-client',
        'client_name' => 'Client',
        'redirect_uris' => ['http://evil.example/cb'],
    ]],
]);

it('rejects duplicate static client ids', function (): void {
    expect(fn (): StaticClientRegistry => new StaticClientRegistry([
        [
            'client_id' => 'duplicate-client',
            'client_name' => 'First client',
            'redirect_uris' => ['https://client.example/first'],
        ],
        [
            'client_id' => 'duplicate-client',
            'client_name' => 'Second client',
            'redirect_uris' => ['https://client.example/second'],
        ],
    ], new ClientMetadataValidator(new RedirectUriValidator())))
        ->toThrow(InvalidArgumentException::class, 'oauth.static_clients[1]: duplicate client_id');
});

it('applies CIMD forbidden-field rules to static clients', function (string $field, mixed $value): void {
    expect(fn () => new StaticClientRegistry([[
        'client_id' => 'static-client',
        'client_name' => 'Client',
        'redirect_uris' => ['https://client.example/callback'],
        $field => $value,
    ]], new ClientMetadataValidator(new RedirectUriValidator())))->toThrow(InvalidArgumentException::class);
})->with([
    ['client_secret', 'secret'],
    ['client_secret_expires_at', 123],
    ['token_endpoint_auth_method', 'client_secret_basic'],
]);

it('rejects a static client without the authorization code grant', function (): void {
    expect(fn () => new StaticClientRegistry([[
        'client_id' => 'static-client',
        'client_name' => 'Client',
        'redirect_uris' => ['https://client.example/callback'],
        'grant_types' => ['refresh_token'],
    ]], new ClientMetadataValidator(new RedirectUriValidator())))->toThrow(InvalidArgumentException::class);
});

it('wraps metadata validation errors with the static client entry index', function (): void {
    $validator = mock(ClientMetadataValidator::class);
    $previous = new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
    $validator->expects('validate')->once()->andThrow($previous);

    try {
        new StaticClientRegistry([
            [
                'client_id' => 'invalid-client',
                'client_name' => 'Client',
                'redirect_uris' => ['https://client.example/callback'],
            ],
        ], $validator);
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toContain('oauth.static_clients[0]')
            ->and($exception->getPrevious())->toBe($previous);

        return;
    }

    throw new RuntimeException('Expected static client configuration to fail.');
});
