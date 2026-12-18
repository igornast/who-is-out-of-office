<?php

declare(strict_types=1);

use App\Module\Holiday\Repository\PublicHolidayCalendarRepositoryInterface;
use App\Module\Holiday\UseCase\Command\SyncCalendarsInUseCommandHandler;
use App\Module\Holiday\UseCase\Command\SyncCalendarCommandHandler;
use App\Tests\_fixtures\Shared\DTO\Holiday\PublicHolidayCalendarDTOFixture;

beforeEach(function (): void {
    $this->repository = mock(PublicHolidayCalendarRepositoryInterface::class);
    $this->syncHandler = mock(SyncCalendarCommandHandler::class);

    $this->handler = new SyncCalendarsInUseCommandHandler(
        calendarRepository: $this->repository,
        syncCalendarHandler: $this->syncHandler
    );
});

it('syncs every calendar the repository returns as in use, inactive ones included', function () {
    $activeCalendar = PublicHolidayCalendarDTOFixture::create([
        'countryCode' => 'US',
        'countryName' => 'United States',
        'isActive' => true,
    ]);
    $inactiveCalendar = PublicHolidayCalendarDTOFixture::create([
        'countryCode' => 'GB',
        'countryName' => 'United Kingdom',
        'isActive' => false,
    ]);

    $this->repository
        ->expects('findActiveOrSelectedByUser')
        ->once()
        ->andReturn([$activeCalendar, $inactiveCalendar]);

    $this->syncHandler
        ->expects('handle')
        ->once()
        ->with('US', 'United States', 2026);

    $this->syncHandler
        ->expects('handle')
        ->once()
        ->with('GB', 'United Kingdom', 2026);

    $this->handler->handle(2026);
});

it('does nothing when no calendars exist', function () {
    $this->repository
        ->expects('findActiveOrSelectedByUser')
        ->once()
        ->andReturn([]);

    $this->syncHandler
        ->shouldNotReceive('handle');

    $this->handler->handle(2026);
});
