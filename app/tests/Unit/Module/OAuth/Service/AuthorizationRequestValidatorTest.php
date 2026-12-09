<?php

declare(strict_types=1);

use App\Module\OAuth\DTO\AuthorizationRequestDTO;
use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\AuthorizationRequestValidator;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\OAuthRequestParameters;
use App\Module\OAuth\Service\RedirectUriValidator;
use App\Module\OAuth\Service\OAuthClientResolver;
use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Shared\Enum\OAuthScopeEnum;

beforeEach(function (): void {
    $this->client = new ValidatedClientMetadataDTO('Verified client', ['https://client.example/callback', 'http://localhost:5000/callback']);
    $this->authorizationValidator = static function (array $clients = []): AuthorizationRequestValidator {
        $resolver = mock(OAuthClientResolver::class);
        $resolver->allows('resolve')->andReturnUsing(static fn (string $clientId): ValidatedClientMetadataDTO => $clients[$clientId] ?? throw new OAuthErrorException('invalid_client', 'Unknown OAuth client.'));

        return new AuthorizationRequestValidator(new OAuthRequestParameters(), new RedirectUriValidator(), new OAuthServerConfig('https://whoisooo.test', 'test'), $resolver);
    };
    $this->validAuthorizationQuery = static fn (array $overrides = []): array => array_replace([
        'response_type' => 'code',
        'client_id' => 'client',
        'redirect_uri' => 'https://client.example/callback',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'leave:read leave:write',
        'resource' => 'https://whoisooo.test/mcp',
        'state' => 'state-value',
    ], $overrides);
});

it('validates an authorization request into a DTO with enum scopes', function (): void {
    $result = ($this->authorizationValidator)(['client' => $this->client])->validate(($this->validAuthorizationQuery)(), 'user');

    expect($result)->toBeInstanceOf(AuthorizationRequestDTO::class)
        ->and($result->scopes)->toBe([OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite])
        ->and($result->clientName)->toBe('Verified client');
});

it('rejects each authorization validation rule with its OAuth error', function (array $overrides, string $error, bool $redirectable): void {
    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)(['client' => $this->client])->validate(($this->validAuthorizationQuery)($overrides), 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => $exception->error === $error && $exception->redirectable === $redirectable);
})->with([
    [['response_type' => 'token'], 'invalid_request', true],
    [['code_challenge_method' => 'plain'], 'invalid_request', true],
    [['code_challenge_method' => null], 'invalid_request', true],
    [['code_challenge' => 'short'], 'invalid_request', true],
    [['scope' => 'offline_access'], 'invalid_scope', true],
    [['scope' => ''], 'invalid_scope', true],
    [['scope' => ' '], 'invalid_scope', true],
    [['resource' => 'https://whoisooo.test/other'], 'invalid_target', true],
    [['state' => str_repeat('x', 501)], 'invalid_request', true],
]);

it('rejects unknown clients and unmatched redirects without redirecting', function (): void {
    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)()->validate(($this->validAuthorizationQuery)(), 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_client' === $exception->error && false === $exception->redirectable);

    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)(['client' => $this->client])->validate(($this->validAuthorizationQuery)(['redirect_uri' => 'https://evil.example/callback']), 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_redirect_uri' === $exception->error && false === $exception->redirectable);
});

it('rejects a default-port redirect when the registered URI omits the port', function (): void {
    $client = new ValidatedClientMetadataDTO('Verified client', ['https://client.example/callback']);

    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)(['client' => $client])->validate(($this->validAuthorizationQuery)([
        'redirect_uri' => 'https://client.example:443/callback',
    ]), 'user'))->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_redirect_uri' === $exception->error);
});

it('stores the canonical resource instead of the submitted trailing slash', function (): void {
    $query = ($this->validAuthorizationQuery)(['resource' => 'https://whoisooo.test/mcp/']);
    $result = ($this->authorizationValidator)(['client' => $this->client])->validate($query, 'user');

    expect($result->resource)->toBe('https://whoisooo.test/mcp');
});

it('rejects missing challenge, response type, and redirect URI with the expected redirectability', function (string $field, bool $redirectable): void {
    $query = ($this->validAuthorizationQuery)();
    unset($query[$field]);

    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)(['client' => $this->client])->validate($query, 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_request' === $exception->error && $exception->redirectable === $redirectable);
})->with([
    ['code_challenge', true],
    ['response_type', true],
    ['redirect_uri', false],
    ['client_id', false],
]);

it('carries the validated redirect URI and state on redirectable errors', function (): void {
    $query = ($this->validAuthorizationQuery)();
    unset($query['code_challenge']);

    try {
        ($this->authorizationValidator)(['client' => $this->client])->validate($query, 'user');
    } catch (OAuthErrorException $exception) {
        expect($exception->redirectUri)->toBe('https://client.example/callback')
            ->and($exception->state)->toBe('state-value');

        return;
    }

    throw new RuntimeException('Expected an OAuth error.');
});

it('rejects array-valued parameters and accepts a loopback redirect on another port', function (): void {
    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)(['client' => $this->client])->validate(($this->validAuthorizationQuery)(['client_id' => ['x']]), 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_request' === $exception->error && false === $exception->redirectable);

    $query = ($this->validAuthorizationQuery)(['redirect_uri' => 'http://localhost:9000/callback']);
    unset($query['scope']);
    $result = ($this->authorizationValidator)(['client' => $this->client])->validate($query, 'user');

    expect($result->scopes)->toBe(OAuthServerConfig::V1_DEFAULT_SCOPES);
});

it('rejects an oversized state with the validated redirect and no state', function (): void {
    $query = ($this->validAuthorizationQuery)(['state' => str_repeat('x', 501)]);

    try {
        ($this->authorizationValidator)(['client' => $this->client])->validate($query, 'user');
    } catch (OAuthErrorException $exception) {
        expect($exception->error)->toBe('invalid_request')
            ->and($exception->description)->toBe('The state parameter is invalid.')
            ->and($exception->redirectUri)->toBe('https://client.example/callback')
            ->and($exception->state)->toBeNull();

        return;
    }

    throw new RuntimeException('Expected an OAuth error.');
});

it('rejects a code challenge with a trailing newline', function (): void {
    $query = ($this->validAuthorizationQuery)(['code_challenge' => str_repeat('a', 43)."\n"]);

    expect(fn (): AuthorizationRequestDTO => ($this->authorizationValidator)(['client' => $this->client])->validate($query, 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_request' === $exception->error);
});
