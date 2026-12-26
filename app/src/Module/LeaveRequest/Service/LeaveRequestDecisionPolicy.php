<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\Service;

use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\RoleEnum;

class LeaveRequestDecisionPolicy
{
    /**
     * @param string[] $roles
     */
    public function canDecide(string $userId, array $roles, LeaveRequestDTO $leaveRequest): bool
    {
        if ($userId === $leaveRequest->user->id) {
            return false;
        }

        if (in_array(RoleEnum::Admin->value, $roles, true)) {
            return true;
        }

        return in_array(RoleEnum::Manager->value, $roles, true) && $leaveRequest->user->managerId === $userId;
    }
}
