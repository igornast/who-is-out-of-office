<?php

declare(strict_types=1);

namespace App\Infrastructure\OAuth;

interface HostResolverInterface
{
    /** @return list<string> */
    public function resolve(string $host): array;
}
