<?php

declare(strict_types=1);

namespace App\Shared\Handler\LeaveRequest\Command;

use App\Shared\Enum\BalanceLedgerSourceEnum;

readonly class SubmitLeaveRequestCommand
{
    public function __construct(
        public string $userId,
        public string $leaveTypeId,
        public \DateTimeImmutable $startDate,
        public \DateTimeImmutable $endDate,
        public BalanceLedgerSourceEnum $source = BalanceLedgerSourceEnum::App,
    ) {
    }
}
