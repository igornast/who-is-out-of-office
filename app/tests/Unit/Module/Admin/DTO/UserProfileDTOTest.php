<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Module\Admin\DTO\UserProfileDTO;
use Ramsey\Uuid\Uuid;

it('drops the region when no holiday calendar is selected', function (): void {
    $dto = new UserProfileDTO(holidayCalendar: null, subdivisionCode: 'DE-BY');

    expect($dto->subdivisionCodeForSelectedCalendar())->toBeNull();
});

it('keeps the region when a holiday calendar is selected', function (): void {
    $dto = new UserProfileDTO(
        holidayCalendar: new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'DE', countryName: 'Germany'),
        subdivisionCode: 'DE-BY',
    );

    expect($dto->subdivisionCodeForSelectedCalendar())->toBe('DE-BY');
});

it('keeps an empty region when a holiday calendar is selected', function (): void {
    $dto = new UserProfileDTO(
        holidayCalendar: new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'DE', countryName: 'Germany'),
    );

    expect($dto->subdivisionCodeForSelectedCalendar())->toBeNull();
});
