<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use Symfony\Component\HttpFoundation\Request;

class OAuthAuthorizeTargetPathValidator
{
    public function isSafe(Request $request, string $target): bool
    {
        $parts = parse_url($target);
        if (!is_array($parts)) {
            return false;
        }

        $path = $parts['path'] ?? null;
        if ('/oauth/authorize' !== $path || array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            return false;
        }

        if (!isset($parts['scheme'], $parts['host'])) {
            return str_starts_with($target, '/') && !str_starts_with($target, '//');
        }

        $targetScheme = strtolower((string) $parts['scheme']);
        $targetPort = (int) ($parts['port'] ?? ('https' === $targetScheme ? 443 : 80));

        return strtolower($request->getScheme()) === $targetScheme
            && strtolower($request->getHost()) === strtolower((string) $parts['host'])
            && (int) $request->getPort() === $targetPort;
    }
}
