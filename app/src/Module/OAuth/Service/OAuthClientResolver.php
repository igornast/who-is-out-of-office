<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\ClientMetadataDocumentFetcherInterface;
use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Module\OAuth\Exception\ClientMetadataFetchException;
use App\Module\OAuth\Exception\OAuthErrorException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

class OAuthClientResolver
{
    public function __construct(
        private readonly StaticClientRegistry $registry,
        private readonly ClientIdUrlValidator $urlValidator,
        private readonly ClientMetadataDocumentFetcherInterface $fetcher,
        private readonly ClientMetadataDocumentValidator $documentValidator,
        #[Target('oauth.client_metadata_cache')]
        private readonly CacheInterface $cache,
        #[Target('oauth_client_metadata_fetch')]
        private readonly RateLimiterFactoryInterface $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resolve(string $clientId, string $rateLimitKey): ValidatedClientMetadataDTO
    {
        $staticClient = $this->registry->find($clientId);
        if (null !== $staticClient) {
            return $staticClient;
        }

        if (!$this->urlValidator->isMetadataDocumentUrl($clientId)) {
            throw new OAuthErrorException('invalid_client', 'Unknown OAuth client.', redirectable: false);
        }

        $cacheKey = 'cimd.'.hash('sha256', $clientId);

        return $this->cache->get($cacheKey, function (ItemInterface $item, bool &$save) use ($clientId, $rateLimitKey): ValidatedClientMetadataDTO {
            $limit = $this->limiter->create($rateLimitKey)->consume();
            if (!$limit->isAccepted()) {
                throw new OAuthErrorException('temporarily_unavailable', 'Client metadata is temporarily unavailable.', 429, false, retryAfter: max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            }

            try {
                $document = $this->fetcher->fetch($clientId);
            } catch (ClientMetadataFetchException $exception) {
                $error = $exception->transient ? 'temporarily_unavailable' : 'invalid_client';
                $status = $exception->transient ? 503 : 400;

                throw new OAuthErrorException($error, 'Client metadata is unavailable or invalid.', $status, false, previous: $exception);
            }

            try {
                $validated = $this->documentValidator->validate($document->document, $clientId);
            } catch (OAuthErrorException $exception) {
                $this->logger->info('[OAUTH][CIMD] Metadata document rejected.', ['client_id' => $clientId, 'reason' => 'invalid_document']);
                throw $exception;
            }

            if (0 === $document->cacheTtlSeconds) {
                $save = false;
            } else {
                $item->expiresAfter($document->cacheTtlSeconds);
            }

            return new ValidatedClientMetadataDTO(
                $validated->clientName,
                $validated->redirectUris,
                (string) parse_url($clientId, PHP_URL_HOST),
            );
        }, 0.0);
    }
}
