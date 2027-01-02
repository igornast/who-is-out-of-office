<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\UseCase\Command;

use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\Enum\LeaveRequestDecisionViolationEnum;
use App\Infrastructure\Slack\Exception\LeaveRequestDecisionRefusedException;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Exception\MalformedIdException;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use Ramsey\Uuid\Uuid;

class UpdateLeaveRequestWithInteractiveNotificationCommandHandler
{
    public function __construct(
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly UserFacadeInterface $userFacade,
    ) {
    }

    public function handle(InteractiveNotificationDTO $notificationDTO): ?LeaveRequestDTO
    {
        if (!Uuid::isValid($notificationDTO->identifier)) {
            throw new MalformedIdException();
        }

        $leaveRequestDTO = $this->leaveRequestFacade->getById($notificationDTO->identifier);

        if (null === $leaveRequestDTO) {
            throw new \RuntimeException(sprintf('Leave request with id "%s" not found', $notificationDTO->identifier));
        }

        $decider = $this->getDeciderOrRefuse($notificationDTO, $leaveRequestDTO);

        if (true === $leaveRequestDTO->isAutoApproved) {
            return $leaveRequestDTO;
        }

        if ($this->isAlreadyWithdrawn($leaveRequestDTO)) {
            return null;
        }

        $leaveRequestDTO->status = $notificationDTO->status;
        $leaveRequestDTO->approvedBy = $decider;

        $transitionApplied = $this->leaveRequestFacade->updateAndRestoreBalanceIfNeeded(
            $leaveRequestDTO,
            BalanceLedgerSourceEnum::Slack,
            $decider->id,
        );

        if (!$transitionApplied) {
            return null;
        }

        return $leaveRequestDTO;
    }

    public function isAlreadyWithdrawn(LeaveRequestDTO $leaveRequestDTO): bool
    {
        return in_array($leaveRequestDTO->status, [LeaveRequestStatusEnum::Rejected, LeaveRequestStatusEnum::Cancelled, LeaveRequestStatusEnum::Withdrawn], true);
    }

    private function getDeciderOrRefuse(InteractiveNotificationDTO $notificationDTO, LeaveRequestDTO $leaveRequestDTO): UserDTO
    {
        $user = null !== $notificationDTO->memberId
            ? $this->userFacade->getUserBySlackMemberId($notificationDTO->memberId)
            : null;

        if (null === $user) {
            throw new LeaveRequestDecisionRefusedException(LeaveRequestDecisionViolationEnum::NotLinked);
        }

        if (!$user->isActive) {
            throw new LeaveRequestDecisionRefusedException(LeaveRequestDecisionViolationEnum::Inactive);
        }

        if (!$this->leaveRequestFacade->canDecide($user, $leaveRequestDTO)) {
            throw new LeaveRequestDecisionRefusedException(LeaveRequestDecisionViolationEnum::NotAllowed);
        }

        return $user;
    }
}
