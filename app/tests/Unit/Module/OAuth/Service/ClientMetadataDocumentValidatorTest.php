<?php

declare(strict_types=1);

use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\ClientMetadataDocumentValidator;
use App\Module\OAuth\Service\ClientMetadataValidator;
use App\Module\OAuth\Service\RedirectUriValidator;

function metadataDocumentValidator(): ClientMetadataDocumentValidator
{
    return new ClientMetadataDocumentValidator(new ClientMetadataValidator(new RedirectUriValidator()));
}

function validMetadataDocument(): array
{
    return [
        'client_id' => 'https://claude.ai/oauth/claude-code-client-metadata',
        'client_name' => 'Claude Code',
        'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ];
}

it('validates Claude Code metadata', function (): void {
    $result = metadataDocumentValidator()->validate(validMetadataDocument(), 'https://claude.ai/oauth/claude-code-client-metadata');

    expect($result->clientName)->toBe('Claude Code')
        ->and($result->redirectUris)->toBe(['http://localhost/callback', 'http://127.0.0.1/callback']);
});

it('rejects invalid documents as non-redirectable invalid clients', function (array $changes): void {
    $document = array_replace(validMetadataDocument(), $changes);

    expect(fn () => metadataDocumentValidator()->validate($document, 'https://claude.ai/oauth/claude-code-client-metadata'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_client' === $exception->error && false === $exception->redirectable);
})->with([
    [['client_id' => 'https://claude.ai/oauth/claude-code-client-metadata/']],
    [['client_id' => 'https://CLAUDE.AI/oauth/claude-code-client-metadata']],
    [['client_id' => null]],
    [['client_secret' => 'secret']],
    [['client_secret_expires_at' => 123]],
    [['token_endpoint_auth_method' => 'client_secret_basic']],
    [['token_endpoint_auth_method' => 'client_secret_post']],
    [['token_endpoint_auth_method' => 'client_secret_jwt']],
    [['token_endpoint_auth_method' => 'private_key_jwt']],
    [['grant_types' => ['refresh_token']]],
    [['grant_types' => 'authorization_code']],
    [['response_types' => ['token']]],
    [['client_name' => '']],
    [['client_name' => "bad\u{0001}name"]],
    [['redirect_uris' => ['http://client.example/cb']]],
    [['redirect_uris' => array_map(static fn (int $i): string => 'https://client.example/cb'.$i, range(1, 11))]],
    [['redirect_uris' => (object) ['uri' => 'https://client.example/cb']]],
]);

it('ignores unknown document fields and values while requiring supported intersections', function (): void {
    $document = validMetadataDocument();
    $document['grant_types'][] = 'unknown';
    $document['response_types'][] = 'unknown';
    $document['client_uri'] = 'https://claude.ai';
    $document['logo_uri'] = 'https://claude.ai/logo.png';
    $document['jwks_uri'] = 'https://claude.ai/jwks';
    $document['unknown'] = ['ignored'];

    expect(metadataDocumentValidator()->validate($document, $document['client_id'])->clientName)->toBe('Claude Code');
});

it('accepts ten redirect URIs', function (): void {
    $document = validMetadataDocument();
    $document['redirect_uris'] = array_map(static fn (int $i): string => 'https://client.example/cb'.$i, range(1, 10));

    expect(metadataDocumentValidator()->validate($document, $document['client_id'])->redirectUris)->toHaveCount(10);
});

it('rejects a non-object metadata document', function (): void {
    expect(fn () => metadataDocumentValidator()->validate([], 'https://claude.ai/oauth/claude-code-client-metadata'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_client' === $exception->error && false === $exception->redirectable);
});

it('keeps the shared validation error as the previous exception', function (): void {
    try {
        metadataDocumentValidator()->validate(array_replace(validMetadataDocument(), ['client_secret' => 'secret']), validMetadataDocument()['client_id']);
    } catch (OAuthErrorException $exception) {
        expect($exception->error)->toBe('invalid_client')
            ->and($exception->getPrevious())->toBeInstanceOf(OAuthErrorException::class)
            ->and($exception->getPrevious()?->error)->toBe('invalid_client_metadata');

        return;
    }

    throw new RuntimeException('Expected an OAuth error.');
});
