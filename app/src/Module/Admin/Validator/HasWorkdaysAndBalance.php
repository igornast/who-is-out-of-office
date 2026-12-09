<?php

declare(strict_types=1);

namespace App\Module\Admin\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute]
class HasWorkdaysAndBalance extends Constraint
{
    public string $noWorkdaysMessage = 'The selected range does not include any workdays.';

    public string $notEnoughBalanceMessage = 'leave_request.validation.insufficient_balance';

    public string $minNoticeDaysMessage = 'Leave requests must be submitted at least {{ days }} days in advance.';

    public string $maxConsecutiveDaysMessage = 'Leave requests cannot exceed {{ days }} consecutive workdays.';

    public string $invalidDateRangeMessage = 'leave_request.validation.invalid_date_range';

    public string $outsideDateWindowMessage = 'leave_request.validation.outside_date_window';

    public function validatedBy(): string
    {
        return HasWorkdaysAndBalanceValidator::class;
    }
}
