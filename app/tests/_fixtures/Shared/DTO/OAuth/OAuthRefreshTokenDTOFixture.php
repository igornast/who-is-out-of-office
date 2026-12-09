<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthRefreshTokenDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Tests\_fixtures\FixtureInterface;
use Faker\Factory;

class OAuthRefreshTokenDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthRefreshTokenDTO
    {
        return new OAuthRefreshTokenDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        $faker = Factory::create();

        return ['id' => $faker->uuid(), 'grantId' => $faker->uuid(), 'clientId' => $faker->uuid(), 'userId' => $faker->uuid(), 'scopes' => [OAuthScopeEnum::LeaveRead], 'resource' => 'http://localhost/mcp', 'expiresAt' => new \DateTimeImmutable('+30 days'), 'rotatedAt' => null];
    }
}
