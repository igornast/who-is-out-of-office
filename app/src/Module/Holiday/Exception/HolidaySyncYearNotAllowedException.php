<?php

declare(strict_types=1);

namespace App\Module\Holiday\Exception;

class HolidaySyncYearNotAllowedException extends \DomainException
{
    /**
     * @param list<int> $allowedYears
     */
    public function __construct(int $year, array $allowedYears)
    {
        parent::__construct(sprintf('Public holidays can only be synced for %s, %d given.', implode(' or ', $allowedYears), $year));
    }
}
