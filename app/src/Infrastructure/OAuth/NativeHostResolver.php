<?php

declare(strict_types=1);

namespace App\Infrastructure\OAuth;

class NativeHostResolver implements HostResolverInterface
{
    /** @return list<string> */
    public function resolve(string $host): array
    {
        /* @phpstan-ignore arrayValues.list */
        return array_values(gethostbynamel($host) ?: []);
    }
}
