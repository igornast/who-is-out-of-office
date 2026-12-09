<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Tests\_fixtures\FixtureInterface;
use Faker\Factory;

class OAuthAccessTokenDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthAccessTokenDTO
    {
        return new OAuthAccessTokenDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        $faker = Factory::create();

        return ['grantId' => $faker->uuid(), 'userId' => $faker->uuid(), 'userEmail' => $faker->email(), 'clientId' => $faker->uuid(), 'resource' => 'http://localhost/mcp', 'scopes' => [OAuthScopeEnum::LeaveRead], 'expiresAt' => new \DateTimeImmutable('+15 minutes')];
    }
}
