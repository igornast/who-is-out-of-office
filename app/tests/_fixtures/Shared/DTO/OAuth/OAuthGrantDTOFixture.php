<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Tests\_fixtures\FixtureInterface;
use Faker\Factory;

class OAuthGrantDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthGrantDTO
    {
        return new OAuthGrantDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        $faker = Factory::create();

        return ['id' => $faker->uuid(), 'userId' => $faker->uuid(), 'clientId' => $faker->uuid(), 'clientName' => $faker->company(), 'scopes' => [OAuthScopeEnum::LeaveRead], 'resource' => 'http://localhost/mcp', 'createdAt' => new \DateTimeImmutable(), 'lastUsedAt' => null];
    }
}
