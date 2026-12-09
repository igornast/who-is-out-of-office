<?php

declare(strict_types=1);

namespace App\Shared\DTO\OAuth;

use App\Shared\Enum\OAuthScopeEnum;

class OAuthTokenPairDTO
{
    /** @param list<OAuthScopeEnum> $scopes */
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public int $expiresIn,
        public array $scopes,
    ) {
    }

    /** @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string} */
    public function toResponseArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $this->expiresIn,
            'refresh_token' => $this->refreshToken,
            'scope' => OAuthScopeEnum::toSpaceSeparated($this->scopes),
        ];
    }
}
