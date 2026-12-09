<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

class HostnameRule
{
    public static function isLdhHostname(string $host): bool
    {
        if ('' === $host || strlen($host) > 253) {
            return false;
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if ('' === $label || strlen($label) > 63 || 1 !== preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/Di', $label)) {
                return false;
            }
        }

        return true;
    }
}
