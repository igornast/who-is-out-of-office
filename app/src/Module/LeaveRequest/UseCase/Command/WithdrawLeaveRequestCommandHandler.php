<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\UseCase\Command;

use App\Module\LeaveRequest\Repository\LeaveRequestRepositoryInterface;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Exception\LeaveRequestNotFoundException;
use App\Shared\Exception\LeaveRequestWithdrawalRejectedException;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;

class WithdrawLeaveRequestCommandHandler
{
    public function __construct(
        private readonly LeaveRequestRepositoryInterface $leaveRequestRepository,
        private readonly UpdateLeaveRequestWithBalanceCommandHandler $updateLeaveRequestWithBalanceHandler,
        private readonly EmailFacadeInterface $emailFacade,
    ) {
    }

    public function handle(WithdrawLeaveRequestCommand $command): LeaveRequestDTO
    {
        $leaveRequest = $this->leaveRequestRepository->findById($command->leaveRequestId);
        if (null === $leaveRequest) {
            throw new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotFound);
        }

        if ($leaveRequest->user->id !== $command->actorUserId) {
            throw new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotOwner);
        }

        if (!in_array($leaveRequest->status, [LeaveRequestStatusEnum::Pending, LeaveRequestStatusEnum::Approved], true)) {
            throw new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotWithdrawable);
        }

        $leaveRequest->status = LeaveRequestStatusEnum::Withdrawn;
        try {
            $transitionApplied = $this->updateLeaveRequestWithBalanceHandler->handle($leaveRequest, $command->source, $command->actorUserId);
        } catch (LeaveRequestNotFoundException) {
            throw new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotFound);
        }

        if (!$transitionApplied) {
            throw new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::StatusChanged);
        }

        $this->emailFacade->sendLeaveRequestWithdrawnEmail($leaveRequest);

        return $leaveRequest;
    }
}
