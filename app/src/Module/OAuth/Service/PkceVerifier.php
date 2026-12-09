<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

class PkceVerifier
{
    public function verify(#[\SensitiveParameter] string $verifier, string $challenge): bool
    {
        if (!preg_match('/\A[A-Za-z0-9\-._~]{43,128}\z/D', $verifier)) {
            return false;
        }

        $digest = hash('sha256', $verifier, true);
        $encoded = rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');

        return hash_equals($challenge, $encoded);
    }
}
