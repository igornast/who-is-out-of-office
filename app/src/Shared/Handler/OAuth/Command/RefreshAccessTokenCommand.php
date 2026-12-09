<?php

declare(strict_types=1);

namespace App\Shared\Handler\OAuth\Command;

readonly class RefreshAccessTokenCommand
{
    public function __construct(
        #[\SensitiveParameter]
        public string $refreshToken,
        public string $clientId,
        public ?string $scope = null,
        public ?string $resource = null,
    ) {
    }
}
