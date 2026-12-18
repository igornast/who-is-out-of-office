<?php

declare(strict_types=1);

namespace App\Module\Holiday\UseCase\Command;

use App\Module\Holiday\Repository\PublicHolidayCalendarRepositoryInterface;

class SyncCalendarsInUseCommandHandler
{
    public function __construct(
        private readonly PublicHolidayCalendarRepositoryInterface $calendarRepository,
        private readonly SyncCalendarCommandHandler $syncCalendarHandler,
    ) {
    }

    public function handle(int $year): void
    {
        $calendars = $this->calendarRepository->findActiveOrSelectedByUser();

        foreach ($calendars as $calendar) {
            $this->syncCalendarHandler->handle($calendar->countryCode, $calendar->countryName, $year);
        }
    }
}
