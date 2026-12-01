<?php

declare(strict_types=1);

use App\Module\Holiday\UseCase\Query\GetSyncableYearsQueryHandler;
use Symfony\Component\Clock\MockClock;

it('returns the current and the next year', function () {
    $handler = new GetSyncableYearsQueryHandler(new MockClock(new DateTimeImmutable('2026-06-15 10:00')));

    expect($handler->handle())->toBe([2026, 2027]);
});

it('uses the clock year on the last day of the year', function () {
    $handler = new GetSyncableYearsQueryHandler(new MockClock(new DateTimeImmutable('2026-12-31 23:59')));

    expect($handler->handle())->toBe([2026, 2027]);
});

it('moves forward on the first day of the year', function () {
    $handler = new GetSyncableYearsQueryHandler(new MockClock(new DateTimeImmutable('2027-01-01 00:00')));

    expect($handler->handle())->toBe([2027, 2028]);
});
