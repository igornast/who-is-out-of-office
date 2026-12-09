<?php

declare(strict_types=1);

use App\Module\Mcp\Service\McpDateParser;
use Symfony\Component\Clock\MockClock;

it('accepts a date inside the submission window', function (): void {
    $parser = new McpDateParser(new MockClock(new DateTimeImmutable('2026-06-15')));

    expect($parser->parse('2026-06-16'))->toEqual(new DateTimeImmutable('2026-06-16'));
});

it('rejects malformed, impossible and out of window dates', function (string $value): void {
    $parser = new McpDateParser(new MockClock(new DateTimeImmutable('2026-06-15')));

    expect($parser->parse($value))->toBeNull();
})->with([
    '2026-02-30',
    '12/24/2026',
    '2026-1-5',
    '',
    '2026-12-24T00:00:00',
    '9999-01-01',
    '2024-12-31',
]);
