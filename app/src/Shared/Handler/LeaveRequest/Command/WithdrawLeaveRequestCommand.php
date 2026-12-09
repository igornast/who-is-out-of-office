<?php

declare(strict_types=1);

namespace App\Shared\Handler\LeaveRequest\Command;

use App\Shared\Enum\BalanceLedgerSourceEnum;

readonly class WithdrawLeaveRequestCommand
{
    public function __construct(
        public string $leaveRequestId,
        public string $actorUserId,
        public BalanceLedgerSourceEnum $source = BalanceLedgerSourceEnum::App,
    ) {
    }
}
