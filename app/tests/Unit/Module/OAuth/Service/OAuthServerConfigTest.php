<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Exception\OAuthServerMisconfiguredException;

it('derives the issuer resource and endpoint URLs', function (): void {
    $config = new OAuthServerConfig('https://whoisooo.test', 'prod');

    expect($config->issuer())->toBe('https://whoisooo.test')
        ->and($config->resource())->toBe('https://whoisooo.test/mcp')
        ->and($config->authorizationEndpoint())->toBe('https://whoisooo.test/oauth/authorize')
        ->and($config->tokenEndpoint())->toBe('https://whoisooo.test/oauth/token')
        ->and($config->revocationEndpoint())->toBe('https://whoisooo.test/oauth/revoke')
        ->and($config->protectedResourceMetadataUrl())->toBe('https://whoisooo.test/.well-known/oauth-protected-resource/mcp')
        ->and($config->host())->toBe('whoisooo.test');
});

it('rejects unusable production base URLs', function (string $url): void {
    (new OAuthServerConfig($url, 'prod'))->assertUsable();
})->with(['http://whoisooo.test', 'https://localhost', 'https://127.0.0.1', 'https://whoisooo.test/app', ''])->throws(OAuthServerMisconfiguredException::class);

it('rejects every unsafe production base URL', function (string $url): void {
    (new OAuthServerConfig($url, 'prod'))->assertUsable();
})->with([
    'https://[::1]',
    'https://[who.example]',
    'http://[localhost]',
    'http://[127.0.0.1]',
    'https://u:p@whoisooo.test',
    'https://whoisooo.test?x=1',
    'https://whoisooo.test#fragment',
    'https://whoisooo.test:abc',
    ' https://whoisooo.test',
])->throws(OAuthServerMisconfiguredException::class);

it('rejects hosts outside the LDH, IPv4, or bracketed IPv6 rules', function (string $url): void {
    (new OAuthServerConfig($url, 'test'))->assertUsable();
})->with(['https://who_is.example', "https://who'is.example", 'https://exämple.com', 'https://[who.example]', 'http://[localhost]', 'http://[127.0.0.1]'])
    ->throws(OAuthServerMisconfiguredException::class);

it('accepts valid IPv4 and bracketed IPv6 hosts outside production', function (string $url): void {
    (new OAuthServerConfig($url, 'test'))->assertUsable();
})->with(['http://127.0.0.1:8080', 'http://[::1]:8080']);

it('allows localhost outside production', function (): void {
    $config = new OAuthServerConfig('http://localhost', 'test');

    $config->assertUsable();
});

it('rejects non-http urls and paths outside production', function (string $url): void {
    (new OAuthServerConfig($url, 'test'))->assertUsable();
})->with(['ftp://localhost', 'http://localhost/path'])->throws(OAuthServerMisconfiguredException::class);

it('normalizes canonical resources', function (): void {
    $config = new OAuthServerConfig('https://WhoIsOoo.Test/', 'prod');

    expect($config->isCanonicalResource('https://whoisooo.test/mcp'))->toBeTrue()
        ->and($config->isCanonicalResource('https://WHOISOOO.TEST/mcp/'))->toBeTrue()
        ->and($config->isCanonicalResource('https://whoisooo.test:443/mcp'))->toBeTrue()
        ->and($config->isCanonicalResource('https://whoisooo.test/other'))->toBeFalse()
        ->and($config->isCanonicalResource('https://other.test/mcp'))->toBeFalse()
        ->and($config->isCanonicalResource('https://whoisooo.test:8443/mcp'))->toBeFalse()
        ->and($config->isCanonicalResource('http://whoisooo.test/mcp'))->toBeFalse()
        ->and($config->isCanonicalResource('https://whoisooo.test/mcp?x=1'))->toBeFalse()
        ->and($config->isCanonicalResource('https://whoisooo.test/mcp#x'))->toBeFalse()
        ->and($config->isCanonicalResource('https://u:p@whoisooo.test/mcp'))->toBeFalse()
        ->and($config->isCanonicalResource('http://['))->toBeFalse()
        ->and($config->isCanonicalResource('http:///mcp'))->toBeFalse()
        ->and($config->isCanonicalResource('https://whoisooo.test:99999/mcp'))->toBeFalse();
});

it('advertises only the explicit v1 scopes', function (): void {
    expect(OAuthServerConfig::V1_DEFAULT_SCOPES)->toBe([OAuthScopeEnum::LeaveRead, OAuthScopeEnum::LeaveWrite])
        ->and(array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, OAuthServerConfig::V1_DEFAULT_SCOPES))->toBe(['leave:read', 'leave:write']);
});
