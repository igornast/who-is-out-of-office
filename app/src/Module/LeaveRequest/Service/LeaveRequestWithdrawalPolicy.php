<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\Service;

use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use Psr\Clock\ClockInterface;

class LeaveRequestWithdrawalPolicy
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function violationFor(string $userId, LeaveRequestDTO $leaveRequest): ?LeaveRequestWithdrawalViolationEnum
    {
        if ($userId !== $leaveRequest->user->id) {
            return LeaveRequestWithdrawalViolationEnum::NotOwner;
        }

        return match ($leaveRequest->status) {
            LeaveRequestStatusEnum::Pending => null,
            LeaveRequestStatusEnum::Approved => $this->hasStarted($leaveRequest) ? LeaveRequestWithdrawalViolationEnum::AlreadyStarted : null,
            default => LeaveRequestWithdrawalViolationEnum::NotWithdrawable,
        };
    }

    private function hasStarted(LeaveRequestDTO $leaveRequest): bool
    {
        return $leaveRequest->startDate < $this->clock->now()->modify('tomorrow');
    }
}
