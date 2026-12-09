<?php

declare(strict_types=1);

namespace App\Module\OAuth\Exception;

class ClientMetadataFetchException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly bool $transient,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
