<?php

declare(strict_types=1);

namespace App\Shared\Service;

use Psr\Clock\ClockInterface;

class LeaveRequestSubmissionDateWindow
{
    /**
     * @return array{from: \DateTimeImmutable, to: \DateTimeImmutable}
     */
    public static function bounds(ClockInterface $clock): array
    {
        $now = $clock->now();

        return [
            'from' => $now->setDate((int) $now->format('Y') - 1, 1, 1)->setTime(0, 0),
            'to' => $now->setDate((int) $now->format('Y') + 1, 12, 31)->setTime(0, 0),
        ];
    }
}
