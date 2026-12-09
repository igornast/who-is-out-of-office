<?php

declare(strict_types=1);

namespace App\Shared\Exception;

use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;

class LeaveRequestWithdrawalRejectedException extends \DomainException
{
    public function __construct(public readonly LeaveRequestWithdrawalViolationEnum $violation)
    {
        parent::__construct($violation->value);
    }
}
