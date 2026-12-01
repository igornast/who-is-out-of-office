<?php

declare(strict_types=1);

namespace App\Module\Holiday\UseCase\Command;

use App\Module\Holiday\Exception\HolidaySyncYearNotAllowedException;
use App\Module\Holiday\Repository\PublicHolidayCalendarRepositoryInterface;
use App\Module\Holiday\Service\HolidayImportReconciler;
use App\Module\Holiday\UseCase\Query\GetSyncableYearsQueryHandler;
use App\Shared\DTO\DataNager\NagerPublicHolidayDTO;
use App\Shared\DTO\Holiday\PublicHolidayCalendarDTO;
use App\Shared\Facade\DateNagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

class SyncCalendarCommandHandler
{
    public function __construct(
        private readonly DateNagerInterface $dateNager,
        private readonly PublicHolidayCalendarRepositoryInterface $calendarRepository,
        private readonly HolidayImportReconciler $reconciler,
        private readonly ClockInterface $clock,
        private readonly GetSyncableYearsQueryHandler $syncableYearsHandler,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(string $countryCode, string $countryName, int $year): void
    {
        $allowedYears = $this->syncableYearsHandler->handle();
        if (!\in_array($year, $allowedYears, true)) {
            throw new HolidaySyncYearNotAllowedException($year, $allowedYears);
        }

        $holidays = $this->keepHolidaysDatedIn(
            $year,
            $countryCode,
            $this->dateNager->getHolidaysForCountry($countryCode, $year),
        );
        $calendarDTO = PublicHolidayCalendarDTO::createFromNager($countryCode, $countryName, $holidays);
        $existing = $this->calendarRepository->findHolidaysForYear($countryCode, $year);
        $reconciliation = $this->reconciler->reconcile($existing, $calendarDTO->holidays, $this->clock->now());
        $this->calendarRepository->applyHolidayReconciliation($calendarDTO, $year, $reconciliation);
    }

    /**
     * @param NagerPublicHolidayDTO[] $holidays
     *
     * @return list<NagerPublicHolidayDTO>
     */
    private function keepHolidaysDatedIn(int $year, string $countryCode, array $holidays): array
    {
        $kept = [];
        $skippedDates = [];

        foreach ($holidays as $holiday) {
            if ((int) $holiday->date->format('Y') === $year) {
                $kept[] = $holiday;
                continue;
            }

            $skippedDates[] = $holiday->date->format('Y-m-d');
        }

        if ([] !== $skippedDates) {
            $this->logger->info(
                sprintf('[HOLIDAY][SYNC]: Skipped %d Nager entries dated outside %d for %s.', count($skippedDates), $year, $countryCode),
                ['dates' => $skippedDates],
            );
        }

        return $kept;
    }
}
