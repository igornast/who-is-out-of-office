<?php

declare(strict_types=1);

namespace App\Shared\DTO\LeaveRequest;

use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;

class LeaveRequestSubmissionCheckDTO
{
    public function __construct(
        public int $workDays,
        public int $currentBalance,
        public bool $affectsBalance,
        public ?LeaveRequestSubmissionViolationEnum $violation = null,
        public ?int $limit = null,
    ) {
    }

    public function isAllowed(): bool
    {
        return null === $this->violation;
    }
}
