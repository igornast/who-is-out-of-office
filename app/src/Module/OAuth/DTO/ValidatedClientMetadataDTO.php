<?php

declare(strict_types=1);

namespace App\Module\OAuth\DTO;

readonly class ValidatedClientMetadataDTO
{
    /** @param list<string> $redirectUris */
    public function __construct(
        public string $clientName,
        public array $redirectUris,
        public ?string $documentHost = null,
    ) {
    }
}
