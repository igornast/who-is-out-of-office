<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

class OAuthRequestParameters
{
    /** @param array<string, mixed> $params */
    public function string(array $params, string $name, int $maxLength = 2048): ?string
    {
        $value = $params[$name] ?? null;

        return is_string($value) && strlen($value) <= $maxLength ? $value : null;
    }
}
