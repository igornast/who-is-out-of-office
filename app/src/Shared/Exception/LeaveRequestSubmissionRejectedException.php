<?php

declare(strict_types=1);

namespace App\Shared\Exception;

use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;

class LeaveRequestSubmissionRejectedException extends \DomainException
{
    public function __construct(
        public readonly LeaveRequestSubmissionViolationEnum $violation,
        public readonly ?int $limit = null,
    ) {
        parent::__construct($violation->messageKey());
    }
}
