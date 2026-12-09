<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

class OAuthTokenGenerator
{
    public const string ACCESS_TOKEN_PREFIX = 'ooo_at_';
    public const string REFRESH_TOKEN_PREFIX = 'ooo_rt_';
    public const string AUTHORIZATION_CODE_PREFIX = 'ooo_ac_';

    /** @return array{raw: string, hash: string} */
    public function generate(string $prefix): array
    {
        $raw = $prefix.$this->base64Url(random_bytes(32));

        return ['raw' => $raw, 'hash' => $this->hash($raw)];
    }

    public function hash(#[\SensitiveParameter] string $raw): string
    {
        return hash('sha256', $raw);
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
