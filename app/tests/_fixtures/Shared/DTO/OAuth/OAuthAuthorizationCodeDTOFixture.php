<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthAuthorizationCodeDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Tests\_fixtures\FixtureInterface;
use Faker\Factory;

class OAuthAuthorizationCodeDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthAuthorizationCodeDTO
    {
        return new OAuthAuthorizationCodeDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        $faker = Factory::create();

        return ['id' => $faker->uuid(), 'userId' => $faker->uuid(), 'clientId' => $faker->uuid(), 'redirectUri' => 'http://localhost/callback', 'codeChallenge' => $faker->sha256(), 'scopes' => [OAuthScopeEnum::LeaveRead], 'resource' => 'http://localhost/mcp', 'expiresAt' => new \DateTimeImmutable('+1 minute'), 'grantId' => null, 'usedAt' => null];
    }
}
