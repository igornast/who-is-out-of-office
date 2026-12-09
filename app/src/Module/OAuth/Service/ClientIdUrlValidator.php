<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

class ClientIdUrlValidator
{
    public function __construct(private readonly OAuthServerConfig $config)
    {
    }

    public function isMetadataDocumentUrl(string $clientId): bool
    {
        if (1 !== preg_match('/\A[\x21-\x7E]{1,255}\z/D', $clientId) || str_contains($clientId, '\\')) {
            return false;
        }

        $authority = substr($clientId, strlen('https://'), (int) strcspn(substr($clientId, strlen('https://')), '/?#'));
        if (str_ends_with($authority, ':')) {
            return false;
        }

        $parts = parse_url($clientId);
        if (!is_array($parts) || 'https' !== strtolower((string) ($parts['scheme'] ?? '')) || !isset($parts['host']) || array_key_exists('port', $parts) || array_key_exists('user', $parts) || array_key_exists('pass', $parts) || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)) {
            return false;
        }

        $host = (string) $parts['host'];
        $labels = explode('.', $host);
        if (count($labels) < 2 || !HostnameRule::isLdhHostname($host) || 1 !== preg_match('/\A[a-z]{2,63}\z/Di', (string) end($labels))) {
            return false;
        }
        if (0 === strcasecmp($host, $this->config->host())) {
            return false;
        }

        $path = $parts['path'] ?? null;
        if (!is_string($path) || '/' === $path) {
            return false;
        }
        $decodedPath = rawurldecode($path);
        foreach (explode('/', $decodedPath) as $segment) {
            if ('.' === $segment || '..' === $segment) {
                return false;
            }
        }

        return true;
    }
}
