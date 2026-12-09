<?php

declare(strict_types=1);

use App\Shared\Service\LeaveRequestSubmissionDateWindow;
use Symfony\Component\Clock\MockClock;

it('spans 1 Jan of last year to 31 Dec of next year', function (): void {
    $bounds = LeaveRequestSubmissionDateWindow::bounds(new MockClock(new DateTimeImmutable('2026-06-15 10:00:00')));

    expect($bounds['from']->format('Y-m-d'))->toBe('2025-01-01')
        ->and($bounds['from']->format('H:i:s'))->toBe('00:00:00')
        ->and($bounds['to']->format('Y-m-d'))->toBe('2027-12-31')
        ->and($bounds['to']->format('H:i:s'))->toBe('00:00:00');
});
