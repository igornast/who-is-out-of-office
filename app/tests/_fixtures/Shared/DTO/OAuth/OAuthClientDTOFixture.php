<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\OAuth;

use App\Shared\DTO\OAuth\OAuthClientDTO;
use App\Tests\_fixtures\FixtureInterface;
use Faker\Factory;

class OAuthClientDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): OAuthClientDTO
    {
        return new OAuthClientDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        $faker = Factory::create();

        return ['id' => $faker->uuid(), 'clientId' => $faker->regexify('[a-z0-9]{32}'), 'clientName' => $faker->company(), 'lastConsentedAt' => new \DateTimeImmutable(), 'createdAt' => new \DateTimeImmutable()];
    }
}
