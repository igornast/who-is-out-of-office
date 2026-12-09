<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\Shared\DTO\LeaveRequest;

use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Tests\_fixtures\FixtureInterface;
use Faker\Factory;

class LeaveRequestSubmissionCheckDTOFixture implements FixtureInterface
{
    public static function create(array $attributes = []): LeaveRequestSubmissionCheckDTO
    {
        return new LeaveRequestSubmissionCheckDTO(...array_merge(self::definitions(), $attributes));
    }

    public static function definitions(): array
    {
        $faker = Factory::create();

        return [
            'workDays' => $faker->numberBetween(1, 10),
            'currentBalance' => $faker->numberBetween(1, 20),
            'affectsBalance' => true,
            'violation' => null,
            'limit' => null,
        ];
    }
}
