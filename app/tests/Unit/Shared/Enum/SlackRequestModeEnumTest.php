<?php

declare(strict_types=1);

use App\Shared\Enum\SlackRequestModeEnum;

it('reads a stored value and falls back to interactive', function (mixed $value, string $expected): void {
    expect(SlackRequestModeEnum::fromStoredValue($value)->value)->toBe($expected);
})->with([
    'interactive' => ['interactive', 'interactive'],
    'informational' => ['informational', 'informational'],
    'null' => [null, 'interactive'],
    'unknown string' => ['buttons', 'interactive'],
    'empty string' => ['', 'interactive'],
    'boolean' => [true, 'interactive'],
    'integer' => [42, 'interactive'],
    'list' => [['informational'], 'interactive'],
]);
