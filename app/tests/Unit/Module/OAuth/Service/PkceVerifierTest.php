<?php

declare(strict_types=1);

use App\Module\OAuth\Service\PkceVerifier;

it('verifies the RFC 7636 S256 vector and rejects malformed verifiers', function (): void {
    $verifier = new PkceVerifier();
    $newlineVerifier = str_repeat('a', 43);
    $newlineChallenge = rtrim(strtr(base64_encode(hash('sha256', $newlineVerifier."\n", true)), '+/', '-_'), '=');

    expect($verifier->verify(
        'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
    ))->toBeTrue()
        ->and($verifier->verify('wrong-verifier-dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjk', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'))->toBeFalse()
        ->and($verifier->verify('too-short', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'))->toBeFalse()
        ->and($verifier->verify(str_repeat('a', 43).'!', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'))->toBeFalse()
        ->and($verifier->verify($newlineVerifier."\n", $newlineChallenge))->toBeFalse();
});
