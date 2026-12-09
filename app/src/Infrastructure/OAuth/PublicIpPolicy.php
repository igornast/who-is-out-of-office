<?php

declare(strict_types=1);

namespace App\Infrastructure\OAuth;

use Symfony\Component\HttpFoundation\IpUtils;

class PublicIpPolicy
{
    /** @var list<string> */
    private const array SPECIAL_SUBNETS = [
        '224.0.0.0/4', '255.255.255.255/32', '192.0.0.0/24', '192.88.99.0/24',
        'ff00::/8', '100::/64', '2001:10::/28', 'fec0::/10',
    ];

    public static function isPublic(string $ip): bool
    {
        if (false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return !IpUtils::checkIp($ip, [...IpUtils::PRIVATE_SUBNETS, ...self::SPECIAL_SUBNETS]);
    }
}
