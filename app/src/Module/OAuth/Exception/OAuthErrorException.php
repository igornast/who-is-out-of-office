<?php

declare(strict_types=1);

namespace App\Module\OAuth\Exception;

class OAuthErrorException extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        public readonly string $description,
        public readonly int $httpStatus = 400,
        public readonly bool $redirectable = false,
        public readonly ?string $redirectUri = null,
        public readonly ?string $state = null,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($description, 0, $previous);
    }
}
