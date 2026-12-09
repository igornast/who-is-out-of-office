<?php

declare(strict_types=1);

namespace App\Shared\Exception;

class LeaveRequestNotFoundException extends \DomainException
{
    public function __construct(string $leaveRequestId)
    {
        parent::__construct(sprintf('Leave request "%s" not found.', $leaveRequestId));
    }
}
