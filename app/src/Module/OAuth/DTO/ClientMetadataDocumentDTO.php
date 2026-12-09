<?php

declare(strict_types=1);

namespace App\Module\OAuth\DTO;

readonly class ClientMetadataDocumentDTO
{
    /** @param array<string, mixed> $document */
    public function __construct(
        public array $document,
        public int $cacheTtlSeconds,
    ) {
    }
}
