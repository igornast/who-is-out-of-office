<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthTokenPairDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Tests\_fixtures\FixtureInterface;

class OAuthTokenPairDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthTokenPairDTO
    {
        return new OAuthTokenPairDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        return ['accessToken' => 'ooo_at_access', 'refreshToken' => 'ooo_rt_refresh', 'expiresIn' => 900, 'scopes' => [OAuthScopeEnum::LeaveRead]];
    }
}
