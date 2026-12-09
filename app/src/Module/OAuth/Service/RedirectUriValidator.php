<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

class RedirectUriValidator
{
    /** @var list<string> */
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1'];

    public function isAcceptable(string $uri): bool
    {
        $unsafeCharacters = preg_match('/[\s\x00-\x1F\x7F]/uD', $uri);
        if (false === $unsafeCharacters || 0 !== $unsafeCharacters || str_contains($uri, '\\')) {
            return false;
        }

        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
            if (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return false;
            }
        } elseif (str_contains($host, '[') || str_contains($host, ']')) {
            return false;
        } elseif (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !HostnameRule::isLdhHostname($host)) {
            return false;
        }

        if ('0.0.0.0' === $host || !('https' === $scheme || ('http' === $scheme && in_array($host, self::LOOPBACK_HOSTS, true)))) {
            return false;
        }
        if (!isset($parts['port'])) {
            return true;
        }

        return 1 === preg_match('/\A(?:[1-9]\d{0,3}|[1-5]\d{4}|6[0-4]\d{3}|65[0-4]\d{2}|655[0-2]\d|6553[0-5])\z/D', (string) $parts['port']);
    }

    /** @param list<string> $registered */
    public function matches(string $requested, array $registered): bool
    {
        foreach ($registered as $candidate) {
            if ($requested === $candidate) {
                return true;
            }

            $requestedLoopback = $this->loopbackWithoutPort($requested);
            $candidateLoopback = $this->loopbackWithoutPort($candidate);
            if (null !== $requestedLoopback && null !== $candidateLoopback && $requestedLoopback === $candidateLoopback) {
                return true;
            }
        }

        return false;
    }

    public function isLoopbackRedirect(string $uri): bool
    {
        return null !== $this->loopbackWithoutPort($uri);
    }

    private function loopbackWithoutPort(string $uri): ?string
    {
        if (0 === preg_match('/[\s\x00-\x1F\x7F]/uD', $uri) && 1 === preg_match('/\Ahttp:\/\/(localhost|127\.0\.0\.1|\[::1\])(?::([1-9][0-9]{0,4}))?([\/?][^#]*)?\z/D', $uri, $matches)) {
            if (isset($matches[2]) && (int) $matches[2] > 65535) {
                return null;
            }

            return preg_replace('/\A(http:\/\/(?:localhost|127\.0\.0\.1|\[::1\]))(?::[1-9][0-9]{0,4})?/D', '$1', $uri);
        }

        return null;
    }
}
