<?php

declare(strict_types=1);

namespace App\Shared\Handler\OAuth\Command;

readonly class ExchangeAuthorizationCodeCommand
{
    public function __construct(
        #[\SensitiveParameter]
        public string $code,
        public string $clientId,
        public string $redirectUri,
        #[\SensitiveParameter]
        public string $codeVerifier,
        public ?string $resource = null,
    ) {
    }
}
