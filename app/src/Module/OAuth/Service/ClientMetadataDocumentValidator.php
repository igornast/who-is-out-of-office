<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Module\OAuth\Exception\OAuthErrorException;

class ClientMetadataDocumentValidator
{
    public function __construct(private readonly ClientMetadataValidator $validator)
    {
    }

    /** @param array<int|string, mixed> $document */
    public function validate(array $document, string $clientId): ValidatedClientMetadataDTO
    {
        if (!array_key_exists('client_id', $document) || !is_string($document['client_id']) || $document['client_id'] !== $clientId) {
            throw new OAuthErrorException('invalid_client', 'Invalid client metadata.');
        }

        try {
            return $this->validator->validate($document);
        } catch (OAuthErrorException $exception) {
            throw new OAuthErrorException('invalid_client', 'Invalid client metadata.', previous: $exception);
        }
    }
}
