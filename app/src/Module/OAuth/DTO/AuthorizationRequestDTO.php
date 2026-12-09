<?php

declare(strict_types=1);

namespace App\Module\OAuth\DTO;

use App\Shared\Enum\OAuthScopeEnum;

readonly class AuthorizationRequestDTO
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $clientId,
        public string $clientName,
        public string $redirectUri,
        public string $codeChallenge,
        public array $scopes,
        public string $resource,
        public ?string $state = null,
        public ?string $clientHost = null,
    ) {
    }
}
