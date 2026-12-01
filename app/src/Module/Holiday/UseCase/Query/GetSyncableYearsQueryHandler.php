<?php

declare(strict_types=1);

namespace App\Module\Holiday\UseCase\Query;

use Psr\Clock\ClockInterface;

class GetSyncableYearsQueryHandler
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /** @return list<int> */
    public function handle(): array
    {
        $currentYear = (int) $this->clock->now()->format('Y');

        return [$currentYear, $currentYear + 1];
    }
}
