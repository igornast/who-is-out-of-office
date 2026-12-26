<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\UseCase\Query;

use App\Module\LeaveRequest\Service\LeaveRequestDecisionPolicy;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\UserDTO;

class CanDecideLeaveRequestQueryHandler
{
    public function __construct(
        private readonly LeaveRequestDecisionPolicy $decisionPolicy,
    ) {
    }

    public function handle(UserDTO $user, LeaveRequestDTO $leaveRequest): bool
    {
        return $this->decisionPolicy->canDecide($user->id, $user->roles, $leaveRequest);
    }
}
