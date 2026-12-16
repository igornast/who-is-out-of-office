<?php

declare(strict_types=1);

namespace App\Module\Admin\Service;

use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;

class LeaveRequestDecisionService
{
    public function __construct(
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly EmailFacadeInterface $emailFacade,
    ) {
    }

    public function approve(LeaveRequestDTO $leaveRequest, UserDTO $approver): bool
    {
        if (!$this->applyDecision($leaveRequest, LeaveRequestStatusEnum::Approved, $approver)) {
            return false;
        }

        $this->emailFacade->sendLeaveRequestApprovedEmail($leaveRequest);

        return true;
    }

    public function reject(LeaveRequestDTO $leaveRequest, UserDTO $approver): bool
    {
        if (!$this->applyDecision($leaveRequest, LeaveRequestStatusEnum::Rejected, $approver)) {
            return false;
        }

        $this->emailFacade->sendLeaveRequestRejectedEmail($leaveRequest);

        return true;
    }

    private function applyDecision(LeaveRequestDTO $leaveRequest, LeaveRequestStatusEnum $decision, UserDTO $approver): bool
    {
        $leaveRequest->status = $decision;
        $leaveRequest->approvedBy = $approver;

        return $this->leaveRequestFacade->updateAndRestoreBalanceIfNeeded(
            $leaveRequest,
            BalanceLedgerSourceEnum::App,
            $approver->id,
        );
    }
}
