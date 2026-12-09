<?php

declare(strict_types=1);

namespace App\Shared\Handler\LeaveRequest\Command;

use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;

final readonly class SaveLeaveRequestCommand
{
    public function __construct(
        public LeaveRequestTypeDTO $leaveRequestTypeDTO,
        public \DateTimeImmutable $startDate,
        public \DateTimeImmutable $endDate,
        public UserDTO $userDTO,
        public BalanceLedgerSourceEnum $source = BalanceLedgerSourceEnum::App,
    ) {
    }
}
