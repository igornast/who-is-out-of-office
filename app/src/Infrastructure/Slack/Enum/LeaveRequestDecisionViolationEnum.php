<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\Enum;

enum LeaveRequestDecisionViolationEnum: string
{
    case NotLinked = 'not_linked';
    case Inactive = 'inactive';
    case NotAllowed = 'not_allowed';
}
