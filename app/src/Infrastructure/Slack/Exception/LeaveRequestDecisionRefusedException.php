<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\Exception;

use App\Infrastructure\Slack\Enum\LeaveRequestDecisionViolationEnum;

class LeaveRequestDecisionRefusedException extends \DomainException
{
    public function __construct(public readonly LeaveRequestDecisionViolationEnum $violation)
    {
        parent::__construct($violation->value);
    }
}
