<?php

declare(strict_types=1);

use App\Tests\_fixtures\Shared\DTO\OAuth\OAuthGrantDTOFixture;

it('returns no host for an HTTPS client URL without a host', function (): void {
    expect(OAuthGrantDTOFixture::create(['clientId' => 'https:///x'])->clientHost())->toBeNull();
});
