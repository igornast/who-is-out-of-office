<?php

declare(strict_types=1);

use App\Infrastructure\OAuth\PublicIpPolicy;

it('blocks private and special-use IPv4 and IPv6 addresses', function (string $ip): void {
    expect(PublicIpPolicy::isPublic($ip))->toBeFalse();
})->with([
    '127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254',
    '100.100.100.200', '0.0.0.0', '224.0.0.1', '255.255.255.255', '192.0.0.8',
    '198.18.0.1', '::1', '::', 'fe80::1', 'fd00:ec2::254', 'fc00::1', 'ff02::1',
    '::ffff:127.0.0.1', '::ffff:8.8.8.8', '::127.0.0.1', '64:ff9b::808:808',
    '2002:c0a8:101::1', '2001:db8::1', '100::1', '192.88.99.1', '2001:10::1', 'fec0::1', 'not-an-ip', '',
]);

it('allows public IPv4 and IPv6 addresses', function (string $ip): void {
    expect(PublicIpPolicy::isPublic($ip))->toBeTrue();
})->with(['1.1.1.1', '8.8.8.8', '160.79.104.10', '2606:4700:4700::1111']);
