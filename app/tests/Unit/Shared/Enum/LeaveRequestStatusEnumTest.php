<?php

declare(strict_types=1);

use App\Shared\Enum\LeaveRequestStatusEnum;

it('builds the translation key for every status', function (LeaveRequestStatusEnum $status): void {
    expect($status->labelKey())->toBe('leave_request.status.'.$status->value);
})->with(LeaveRequestStatusEnum::cases());
