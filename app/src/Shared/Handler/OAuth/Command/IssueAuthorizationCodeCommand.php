<?php

declare(strict_types=1);

namespace App\Shared\Handler\OAuth\Command;

use App\Shared\Enum\OAuthScopeEnum;

readonly class IssueAuthorizationCodeCommand
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $userId,
        public string $clientId,
        public string $clientName,
        public string $redirectUri,
        public string $codeChallenge,
        public array $scopes,
        public string $resource,
    ) {
    }
}
