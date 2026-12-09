<?php

declare(strict_types=1);

use App\Module\OAuth\Service\HostnameRule;

it('accepts valid LDH hostnames', function (string $host): void {
    expect(HostnameRule::isLdhHostname($host))->toBeTrue();
})->with(['claude.ai', 'localhost', 'a-b.example', 'CLAUDE.AI']);

it('accepts real ASCII punycode labels as LDH hostnames', function (): void {
    expect(HostnameRule::isLdhHostname('xn--e1awd7f.com'))->toBeTrue();
});

it('rejects invalid LDH hostnames', function (string $host): void {
    expect(HostnameRule::isLdhHostname($host))->toBeFalse();
})->with([
    '',
    'a..b',
    '-a.example',
    'a-.example',
    'a_b.example',
    'exämple.com',
    'xn--.example',
    'a.xn--',
    'whoisooo.test.',
    "claude.ai\n",
    str_repeat('a', 64).'.test',
    implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 62)]),
]);

it('enforces the maximum hostname length', function (): void {
    expect(HostnameRule::isLdhHostname(implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 61)])))->toBeTrue();
});
