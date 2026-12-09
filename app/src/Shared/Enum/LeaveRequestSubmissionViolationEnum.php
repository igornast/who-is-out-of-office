<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum LeaveRequestSubmissionViolationEnum: string
{
    case UnknownLeaveType = 'unknown_leave_type';
    case InvalidDateRange = 'invalid_date_range';
    case OutsideDateWindow = 'outside_date_window';
    case MinNotice = 'min_notice';
    case MaxConsecutiveDays = 'max_consecutive_days';
    case NoWorkdays = 'no_workdays';
    case InsufficientBalance = 'insufficient_balance';

    public function messageKey(): string
    {
        return 'leave_request.validation.'.$this->value;
    }
}
