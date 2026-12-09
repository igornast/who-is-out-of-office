<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum LeaveRequestWithdrawalViolationEnum: string
{
    case NotFound = 'not_found';
    case NotOwner = 'not_owner';
    case NotWithdrawable = 'not_withdrawable';
    case StatusChanged = 'status_changed';
}
