<?php

declare(strict_types=1);

use App\Shared\Enum\OAuthScopeEnum;

it('rejects the zero scope instead of filtering it out', function (): void {
    expect(fn (): array => OAuthScopeEnum::fromSpaceSeparated('0'))->toThrow(ValueError::class);
});

it('deduplicates repeated scopes', function (): void {
    expect(OAuthScopeEnum::fromSpaceSeparated('leave:read leave:read'))->toBe([OAuthScopeEnum::LeaveRead]);
});
