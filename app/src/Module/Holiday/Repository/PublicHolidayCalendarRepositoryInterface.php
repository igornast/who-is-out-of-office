<?php

declare(strict_types=1);

namespace App\Module\Holiday\Repository;

use App\Shared\DTO\Holiday\HolidayReconciliationDTO;
use App\Shared\DTO\Holiday\PublicHolidayCalendarDTO;
use App\Shared\DTO\Holiday\PublicHolidayDTO;

interface PublicHolidayCalendarRepositoryInterface
{
    public function findByCountryCode(string $countryCode): ?PublicHolidayCalendarDTO;

    /**
     * @return list<PublicHolidayDTO>
     */
    public function findHolidaysForYear(string $countryCode, int $year): array;

    public function applyHolidayReconciliation(PublicHolidayCalendarDTO $calendarDTO, int $year, HolidayReconciliationDTO $reconciliation): void;

    /**
     * @return PublicHolidayCalendarDTO[]
     */
    public function findAll(): array;

    /**
     * @return PublicHolidayCalendarDTO[]
     */
    public function findActiveOrSelectedByUser(): array;

    public function updateActive(string $calendarId, bool $isActive): void;

    /**
     * @param list<string> $countryCodes
     *
     * @return PublicHolidayCalendarDTO[]
     */
    public function findByCountryCodes(array $countryCodes): array;
}
