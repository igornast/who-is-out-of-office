<?php

declare(strict_types=1);

namespace App\Module\OAuth;

use App\Module\OAuth\DTO\ClientMetadataDocumentDTO;

interface ClientMetadataDocumentFetcherInterface
{
    public function fetch(string $url): ClientMetadataDocumentDTO;
}
