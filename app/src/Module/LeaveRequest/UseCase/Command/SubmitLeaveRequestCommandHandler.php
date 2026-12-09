<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\UseCase\Command;

use App\Module\LeaveRequest\Repository\LeaveRequestTypeRepositoryInterface;
use App\Module\LeaveRequest\UseCase\Query\CheckLeaveRequestSubmissionQueryHandler;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Exception\LeaveRequestSubmissionRejectedException;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SaveLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;

class SubmitLeaveRequestCommandHandler
{
    public function __construct(
        private readonly CheckLeaveRequestSubmissionQueryHandler $checkSubmissionHandler,
        private readonly SaveLeaveRequestCommandHandler $saveLeaveRequestHandler,
        private readonly UserFacadeInterface $userFacade,
        private readonly LeaveRequestTypeRepositoryInterface $leaveTypeRepository,
    ) {
    }

    public function handle(SubmitLeaveRequestCommand $command): LeaveRequestDTO
    {
        $user = $this->userFacade->getUser($command->userId);
        if (null === $user) {
            throw new \DomainException(sprintf('User "%s" was not found.', $command->userId));
        }

        $leaveType = $this->leaveTypeRepository->findById($command->leaveTypeId);
        $check = $this->checkSubmissionHandler->evaluate($user, $leaveType, $command->startDate, $command->endDate);
        if (!$check->isAllowed()) {
            throw new LeaveRequestSubmissionRejectedException($check->violation ?? throw new \LogicException('A rejected submission must have a violation.'), $check->limit);
        }

        return $this->saveLeaveRequestHandler->handle(new SaveLeaveRequestCommand(
            leaveRequestTypeDTO: $leaveType ?? throw new \LogicException('An allowed submission must have a leave type.'),
            startDate: $command->startDate,
            endDate: $command->endDate,
            userDTO: $user,
            source: $command->source,
        ), $check->workDays);
    }
}
