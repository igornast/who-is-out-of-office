<?php

declare(strict_types=1);

use App\Infrastructure\OAuth\NativeHostResolver;

it('resolves localhost without touching external DNS', function (): void {
    expect((new NativeHostResolver())->resolve('localhost'))->toContain('127.0.0.1');
});

it('returns an IPv4 literal as the only answer', function (): void {
    expect((new NativeHostResolver())->resolve('127.0.0.1'))->toBe(['127.0.0.1']);
});
