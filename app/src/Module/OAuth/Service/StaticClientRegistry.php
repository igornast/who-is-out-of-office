<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Module\OAuth\Exception\OAuthErrorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class StaticClientRegistry
{
    /** @var array<int|string, ValidatedClientMetadataDTO> */
    private array $clientsById = [];

    /** @param array<int, mixed> $clients */
    public function __construct(
        #[Autowire('%oauth.static_clients%')]
        array $clients,
        ClientMetadataValidator $validator,
    ) {
        if (!array_is_list($clients)) {
            throw new \InvalidArgumentException('Invalid OAuth static client configuration: oauth.static_clients must be a list.');
        }

        foreach ($clients as $index => $client) {
            if (!is_array($client)) {
                throw new \InvalidArgumentException(sprintf('Invalid OAuth static client oauth.static_clients[%d]: entry must be an array.', $index));
            }

            $clientId = $client['client_id'] ?? null;
            if (!is_string($clientId)) {
                throw new \InvalidArgumentException(sprintf('Invalid OAuth static client oauth.static_clients[%d]: client_id must be a string.', $index));
            }
            if (1 !== preg_match('/^[\x21-\x7E]{1,255}$/D', $clientId)) {
                throw new \InvalidArgumentException(sprintf('Invalid OAuth static client oauth.static_clients[%d]: client_id must be 1 to 255 printable ASCII characters.', $index));
            }

            if (array_key_exists($clientId, $this->clientsById)) {
                throw new \InvalidArgumentException(sprintf('Invalid OAuth static client oauth.static_clients[%d]: duplicate client_id.', $index));
            }

            try {
                $metadata = $validator->validate($client);
            } catch (OAuthErrorException $exception) {
                throw new \InvalidArgumentException(sprintf('Invalid OAuth static client oauth.static_clients[%d]: %s', $index, $exception->getMessage()), previous: $exception);
            }

            $this->clientsById[$clientId] = $metadata;
        }
    }

    public function find(string $clientId): ?ValidatedClientMetadataDTO
    {
        return $this->clientsById[$clientId] ?? null;
    }
}
