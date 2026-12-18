<?php

declare(strict_types=1);

use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Query\CalculateWorkdaysQuery;

function regionalHolidayWorkDaysOn(LeaveRequestFacadeInterface $facade, string $monthDay, ?string $subdivisionCode): int
{
    $day = new DateTimeImmutable(sprintf('%s-%s', date('Y'), $monthDay));

    return $facade->calculateWorkDays(new CalculateWorkdaysQuery(
        startDate: $day,
        endDate: $day,
        userWorkingDays: [1, 2, 3, 4, 5, 6, 7],
        holidayCalendarCountryCode: 'DE',
        subdivisionCode: $subdivisionCode,
    ));
}

beforeEach(function (): void {
    self::bootKernel();
    $this->facade = self::getContainer()->get(LeaveRequestFacadeInterface::class);
});

afterEach(function (): void {
    self::ensureKernelShutdown();
});

it('counts August 15 as a workday for a user without a region', function (): void {
    expect(regionalHolidayWorkDaysOn($this->facade, '08-15', null))->toBe(1);
});

it('counts January 6 as a workday for a user without a region', function (): void {
    expect(regionalHolidayWorkDaysOn($this->facade, '01-06', null))->toBe(1);
});

it('does not count a national holiday as a workday for a user without a region', function (): void {
    expect(regionalHolidayWorkDaysOn($this->facade, '10-03', null))->toBe(0);
});

it('does not count a regional holiday as a workday for a user in that region', function (): void {
    expect(regionalHolidayWorkDaysOn($this->facade, '08-15', 'DE-SL'))->toBe(0)
        ->and(regionalHolidayWorkDaysOn($this->facade, '01-06', 'DE-BY'))->toBe(0);
});

it('counts a holiday of another region as a workday', function (): void {
    expect(regionalHolidayWorkDaysOn($this->facade, '08-15', 'DE-BY'))->toBe(1);
});
