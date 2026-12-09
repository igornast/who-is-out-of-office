<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthTokenGenerator;

it('generates opaque base64url tokens and stable sha256 hashes', function (): void {
    $generator = new OAuthTokenGenerator();
    $token = $generator->generate(OAuthTokenGenerator::ACCESS_TOKEN_PREFIX);

    expect($token['raw'])->toStartWith('ooo_at_')
        ->and(substr($token['raw'], 7))->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($token['hash'])->toBe(hash('sha256', $token['raw']))
        ->and($generator->hash($token['raw']))->toBe($token['hash']);
});
