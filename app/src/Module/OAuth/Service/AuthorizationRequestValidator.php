<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\DTO\AuthorizationRequestDTO;
use App\Module\OAuth\Exception\OAuthErrorException;
use App\Shared\Enum\OAuthScopeEnum;

class AuthorizationRequestValidator
{
    public function __construct(
        private readonly OAuthRequestParameters $parameters,
        private readonly RedirectUriValidator $redirectUriValidator,
        private readonly OAuthServerConfig $config,
        private readonly OAuthClientResolver $clientResolver,
    ) {
    }

    /** @param array<string, mixed> $query */
    public function validate(array $query, string $rateLimitKey): AuthorizationRequestDTO
    {
        $clientId = $this->requiredString($query, 'client_id', false);
        $client = $this->clientResolver->resolve($clientId, $rateLimitKey);

        $redirectUri = $this->requiredString($query, 'redirect_uri', false);
        if (!$this->redirectUriValidator->matches($redirectUri, $client->redirectUris)) {
            throw new OAuthErrorException('invalid_redirect_uri', 'The redirect URI is not registered.', redirectable: false);
        }

        $redirectState = $this->redirectState($query);
        $responseType = $this->parameters->string($query, 'response_type');
        if ('code' !== $responseType) {
            throw $this->invalidRequest('Only the authorization code response type is supported.', redirectUri: $redirectUri, state: $redirectState);
        }

        $method = $this->parameters->string($query, 'code_challenge_method');
        if ('S256' !== $method) {
            throw $this->invalidRequest('Only S256 code challenges are supported.', redirectUri: $redirectUri, state: $redirectState);
        }

        $challenge = $this->requiredString($query, 'code_challenge', true, $redirectUri, $redirectState);
        if (1 !== preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $challenge)) {
            throw $this->invalidRequest('The code challenge is invalid.', redirectUri: $redirectUri, state: $redirectState);
        }

        $scope = $this->optionalString($query, 'scope', 2048, $redirectUri, $redirectState);
        /** @var list<OAuthScopeEnum> $scopes */
        $scopes = null === $scope ? OAuthServerConfig::V1_DEFAULT_SCOPES : $this->parseScopes($scope, $redirectUri, $redirectState);
        $resource = $this->optionalString($query, 'resource', 2048, $redirectUri, $redirectState) ?? $this->config->resource();
        if (!$this->config->isCanonicalResource($resource)) {
            throw new OAuthErrorException('invalid_target', 'The resource is invalid.', redirectable: true, redirectUri: $redirectUri, state: $redirectState);
        }

        $state = $this->optionalString($query, 'state', 500, $redirectUri, null);

        return new AuthorizationRequestDTO($clientId, $client->clientName, $redirectUri, $challenge, $scopes, $this->config->resource(), $state, $client->documentHost);
    }

    /** @param array<string, mixed> $query */
    private function requiredString(array $query, string $name, bool $redirectable = true, ?string $redirectUri = null, ?string $state = null): string
    {
        $value = $this->parameters->string($query, $name);
        if (null !== $value) {
            return $value;
        }
        if ('client_id' === $name) {
            if (array_key_exists($name, $query) && !is_string($query[$name])) {
                throw $this->invalidRequest('The client_id parameter is invalid.', false);
            }
            throw $this->invalidRequest('The client_id parameter is required.', false);
        }

        throw $this->invalidRequest(sprintf('The %s parameter is required.', $name), $redirectable, $redirectUri, $state);
    }

    /** @param array<string, mixed> $query */
    private function optionalString(array $query, string $name, int $maxLength = 2048, ?string $redirectUri = null, ?string $state = null): ?string
    {
        if (!array_key_exists($name, $query)) {
            return null;
        }
        $value = $this->parameters->string($query, $name, $maxLength);
        if (null === $value) {
            throw $this->invalidRequest(sprintf('The %s parameter is invalid.', $name), redirectUri: $redirectUri, state: $state);
        }

        return $value;
    }

    /** @return list<OAuthScopeEnum> */
    private function parseScopes(string $scope, string $redirectUri, ?string $state): array
    {
        if ('' === trim($scope)) {
            throw new OAuthErrorException('invalid_scope', 'The requested scope is invalid.', redirectable: true, redirectUri: $redirectUri, state: $state);
        }

        try {
            return OAuthScopeEnum::fromSpaceSeparated($scope);
        } catch (\ValueError) {
            throw new OAuthErrorException('invalid_scope', 'The requested scope is invalid.', redirectable: true, redirectUri: $redirectUri, state: $state);
        }
    }

    private function invalidRequest(string $description, bool $redirectable = true, ?string $redirectUri = null, ?string $state = null): OAuthErrorException
    {
        return new OAuthErrorException('invalid_request', $description, redirectable: $redirectable, redirectUri: $redirectUri, state: $state);
    }

    /** @param array<string, mixed> $query */
    private function redirectState(array $query): ?string
    {
        $state = $this->parameters->string($query, 'state', 500);

        return is_string($state) ? $state : null;
    }
}
