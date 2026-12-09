<?php

declare(strict_types=1);

namespace App\Infrastructure\OAuth;

use App\Module\OAuth\ClientMetadataDocumentFetcherInterface;
use App\Module\OAuth\DTO\ClientMetadataDocumentDTO;
use App\Module\OAuth\Exception\ClientMetadataFetchException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ClientMetadataDocumentFetcher implements ClientMetadataDocumentFetcherInterface
{
    private const int MAX_BYTES = 5120;
    private const float DEADLINE_SECONDS = 3.0;
    private const float IDLE_TIMEOUT_SECONDS = 2.0;
    private const int DEFAULT_TTL_SECONDS = 3600;
    private const int MIN_TTL_SECONDS = 60;
    private const int MAX_TTL_SECONDS = 86400;

    public const array TRANSPORT_OPTIONS = [
        'no_proxy' => '*',
        'max_redirects' => 0,
        'headers' => [
            'Accept' => 'application/json',
            'Accept-Encoding' => 'identity',
        ],
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly HostResolverInterface $hostResolver,
        private readonly PublicIpPolicy $ipPolicy,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function fetch(string $url): ClientMetadataDocumentDTO
    {
        $startedAt = $this->timestamp();
        $host = (string) parse_url($url, PHP_URL_HOST);
        $addresses = $this->hostResolver->resolve($host);

        if ([] === $addresses) {
            return $this->fail($url, 'dns', true);
        }

        foreach ($addresses as $address) {
            if (!$this->ipPolicy::isPublic($address)) {
                return $this->fail($url, 'blocked_address', false);
            }
        }

        $remaining = self::DEADLINE_SECONDS - ($this->timestamp() - $startedAt);
        if (0 >= $remaining) {
            return $this->fail($url, 'deadline', true);
        }

        $tooLarge = false;
        $options = self::TRANSPORT_OPTIONS + [
            'resolve' => [$host => $addresses[0]],
            'timeout' => min(self::IDLE_TIMEOUT_SECONDS, $remaining),
            'max_duration' => $remaining,
            'on_progress' => static function (int $dlNow) use (&$tooLarge): void {
                if (self::MAX_BYTES < $dlNow) {
                    $tooLarge = true;
                    throw new \RuntimeException('Metadata document is too large.');
                }
            },
        ];

        try {
            $response = $this->httpClient->request('GET', $url, $options);
            $status = $response->getStatusCode();
            if (300 <= $status && 400 > $status) {
                return $this->fail($url, 'redirect', false);
            }
            if (200 !== $status) {
                return $this->fail($url, 'status', 429 === $status || 500 <= $status);
            }

            $headers = $response->getHeaders(false);
            $this->assertHeaders($url, $headers);
            $body = $response->getContent(false);
            $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($document) || array_is_list($document)) {
                return $this->fail($url, 'invalid_json', false);
            }

            return new ClientMetadataDocumentDTO($document, $this->cacheTtl($headers));
        } catch (\JsonException $exception) {
            return $this->fail($url, 'invalid_json', false, $exception);
        } catch (TransportExceptionInterface $exception) {
            return $this->fail($url, $tooLarge ? 'too_large' : 'transport', !$tooLarge, $exception);
        }
    }

    /** @param array<string, list<string>> $headers */
    private function assertHeaders(string $url, array $headers): void
    {
        $encoding = strtolower(trim($headers['content-encoding'][0] ?? ''));
        if ('' !== $encoding && 'identity' !== $encoding) {
            $this->fail($url, 'content_encoding', false);
        }

        $contentLength = $headers['content-length'][0] ?? null;
        if (null !== $contentLength && ctype_digit($contentLength) && self::MAX_BYTES < (int) $contentLength) {
            $this->fail($url, 'too_large', false);
        }

        $contentType = strtolower(trim(explode(';', $headers['content-type'][0] ?? '', 2)[0]));
        $isJson = 'application/json' === $contentType
            || str_starts_with($contentType, 'application/') && str_ends_with($contentType, '+json');
        if (!$isJson) {
            $this->fail($url, 'content_type', false);
        }
    }

    /** @param array<string, list<string>> $headers */
    private function cacheTtl(array $headers): int
    {
        $cacheControl = strtolower(implode(',', $headers['cache-control'] ?? []));
        if (str_contains($cacheControl, 'no-store') || str_contains($cacheControl, 'no-cache')) {
            return 0;
        }

        if (!preg_match('/(?:^|,)\s*max-age\s*=\s*(\d+)/', $cacheControl, $matches)) {
            return self::DEFAULT_TTL_SECONDS;
        }

        $age = $headers['age'][0] ?? '0';
        $remaining = (int) $matches[1] - (ctype_digit($age) ? (int) $age : 0);

        return 0 >= $remaining ? 0 : max(self::MIN_TTL_SECONDS, min(self::MAX_TTL_SECONDS, $remaining));
    }

    private function timestamp(): float
    {
        $now = $this->clock->now();

        return (float) $now->format('U.u');
    }

    private function fail(string $url, string $reason, bool $transient, ?\Throwable $previous = null): never
    {
        $context = ['client_id' => $url, 'reason' => $reason];
        if ('blocked_address' === $reason || $transient) {
            $this->logger->error('[OAUTH][CIMD] Metadata document fetch failed.', $context);
        } else {
            $this->logger->info('[OAUTH][CIMD] Metadata document rejected.', $context);
        }

        throw new ClientMetadataFetchException($reason, $transient, $previous);
    }
}
