<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Module\OAuth\Exception\OAuthErrorException;

class ClientMetadataValidator
{
    public function __construct(private readonly RedirectUriValidator $redirectUriValidator)
    {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function validate(array $metadata): ValidatedClientMetadataDTO
    {
        $name = $metadata['client_name'] ?? null;
        $controlCharacterMatch = is_string($name) ? preg_match('/\p{C}/u', $name) : 0;
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8') || '' === trim($name) || mb_strlen($name) > 100 || 0 !== $controlCharacterMatch) {
            throw new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
        }

        $redirectUris = $metadata['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || !array_is_list($redirectUris) || 0 === count($redirectUris) || count($redirectUris) > 10) {
            throw new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
        }
        $validRedirectUris = [];
        foreach ($redirectUris as $uri) {
            if (!is_string($uri)) {
                throw new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
            }
            if (strlen($uri) > 2048 || !$this->redirectUriValidator->isAcceptable($uri)) {
                throw new OAuthErrorException('invalid_redirect_uri', 'Invalid redirect URI.');
            }
            $validRedirectUris[] = $uri;
        }
        if (count($redirectUris) !== count(array_unique($redirectUris, SORT_STRING))) {
            throw new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
        }
        if (array_key_exists('client_secret', $metadata) || array_key_exists('client_secret_expires_at', $metadata) || (array_key_exists('token_endpoint_auth_method', $metadata) && 'none' !== $metadata['token_endpoint_auth_method'])) {
            throw new OAuthErrorException('invalid_client_metadata', 'Only public clients are supported.');
        }
        $this->validateList($metadata, 'grant_types', ['authorization_code']);
        $this->validateList($metadata, 'response_types', ['code']);

        return new ValidatedClientMetadataDTO($name, $validRedirectUris);
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<string>         $allowed
     */
    private function validateList(array $metadata, string $field, array $allowed): void
    {
        if (!array_key_exists($field, $metadata)) {
            return;
        }
        $values = $metadata[$field];
        if (!is_array($values) || !array_is_list($values) || 0 === count($values)) {
            throw new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
        }
        $containsAllowedValue = false;
        foreach ($values as $value) {
            if (in_array($value, $allowed, true)) {
                $containsAllowedValue = true;
                break;
            }
        }
        if (!$containsAllowedValue) {
            throw new OAuthErrorException('invalid_client_metadata', 'Invalid client metadata.');
        }
    }
}
