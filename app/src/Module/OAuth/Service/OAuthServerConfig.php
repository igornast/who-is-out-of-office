<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Shared\Enum\AppEnvironmentEnum;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class OAuthServerConfig
{
    public const int AUTHORIZATION_CODE_TTL_SECONDS = 60;
    public const int ACCESS_TOKEN_TTL_SECONDS = 900;
    public const int REFRESH_TOKEN_TTL_SECONDS = 2592000;

    /** @var list<OAuthScopeEnum> */
    public const array V1_DEFAULT_SCOPES = [OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite];

    /** @var list<string> */
    private const array LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    public function __construct(
        #[Autowire(env: 'APP_BASE_URL')]
        private readonly string $appBaseUrl,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    public function issuer(): string
    {
        $parts = parse_url($this->appBaseUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return rtrim($this->appBaseUrl, '/');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if (str_contains($host, ':')) {
            $host = '['.$host.']';
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public function resource(): string
    {
        return $this->issuer().'/mcp';
    }

    public function authorizationEndpoint(): string
    {
        return $this->issuer().'/oauth/authorize';
    }

    public function tokenEndpoint(): string
    {
        return $this->issuer().'/oauth/token';
    }

    public function revocationEndpoint(): string
    {
        return $this->issuer().'/oauth/revoke';
    }

    public function protectedResourceMetadataUrl(): string
    {
        return $this->issuer().'/.well-known/oauth-protected-resource/mcp';
    }

    public function host(): string
    {
        $host = parse_url($this->issuer(), PHP_URL_HOST);

        return is_string($host) ? trim(strtolower($host), '[]') : '';
    }

    public function assertUsable(): void
    {
        $parts = parse_url($this->appBaseUrl);
        $rawHost = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '';
        $host = $this->host();
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $path = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : '';

        if ('' === $this->appBaseUrl || $this->appBaseUrl !== trim($this->appBaseUrl) || !is_array($parts) || '' === $host || '' === $scheme || ('/' !== $path && '' !== $path) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new OAuthServerMisconfiguredException();
        }

        if (AppEnvironmentEnum::PROD->value === $this->environment && ('https' !== $scheme || in_array($host, self::LOCAL_HOSTS, true))) {
            throw new OAuthServerMisconfiguredException();
        }

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new OAuthServerMisconfiguredException();
        }

        $isBracketed = str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']');
        if ($isBracketed) {
            if (false === filter_var(substr($rawHost, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw new OAuthServerMisconfiguredException();
            }
        } elseif (!HostnameRule::isLdhHostname($rawHost)) {
            throw new OAuthServerMisconfiguredException();
        }
    }

    public function isCanonicalResource(string $resource): bool
    {
        $this->assertUsable();

        $canonical = parse_url($this->resource());
        $candidate = parse_url(rtrim($resource, '/'));
        if (!is_array($canonical) || !is_array($candidate)) {
            return false;
        }

        return strtolower((string) ($canonical['scheme'] ?? '')) === strtolower((string) ($candidate['scheme'] ?? ''))
            && strtolower(trim((string) ($canonical['host'] ?? ''), '[]')) === strtolower(trim((string) ($candidate['host'] ?? ''), '[]'))
            && ((int) ($canonical['port'] ?? ('https' === strtolower((string) ($canonical['scheme'] ?? '')) ? 443 : 80))) === ((int) ($candidate['port'] ?? ('https' === strtolower((string) ($candidate['scheme'] ?? '')) ? 443 : 80)))
            && '/mcp' === ($candidate['path'] ?? '')
            && !isset($candidate['query'])
            && !isset($candidate['fragment'])
            && !isset($candidate['user'])
            && !isset($candidate['pass']);
    }
}
