<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\UseCase\Query;

use App\Module\LeaveRequest\Service\LeaveRequestWithdrawalPolicy;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\UserDTO;

class CanWithdrawLeaveRequestQueryHandler
{
    public function __construct(
        private readonly LeaveRequestWithdrawalPolicy $withdrawalPolicy,
    ) {
    }

    public function handle(UserDTO $user, LeaveRequestDTO $leaveRequest): bool
    {
        return null === $this->withdrawalPolicy->violationFor($user->id, $leaveRequest);
    }
}
