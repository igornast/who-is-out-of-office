<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\UseCase\Query;

use App\Module\LeaveRequest\Repository\LeaveRequestTypeRepositoryInterface;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Query\CalculateWorkdaysQuery;
use App\Shared\Service\LeaveRequestSubmissionDateWindow;
use Psr\Clock\ClockInterface;

class CheckLeaveRequestSubmissionQueryHandler
{
    public function __construct(
        private readonly UserFacadeInterface $userFacade,
        private readonly LeaveRequestTypeRepositoryInterface $leaveTypeRepository,
        private readonly CalculateWorkDaysQueryHandler $calculateWorkDaysHandler,
        private readonly AppSettingsFacadeInterface $appSettingsFacade,
        private readonly ClockInterface $clock,
    ) {
    }

    public function handle(SubmitLeaveRequestCommand $command): LeaveRequestSubmissionCheckDTO
    {
        $user = $this->userFacade->getUser($command->userId);
        if (null === $user) {
            throw new \DomainException(sprintf('User "%s" was not found.', $command->userId));
        }

        $leaveType = $this->leaveTypeRepository->findById($command->leaveTypeId);

        return $this->evaluate($user, $leaveType, $command->startDate, $command->endDate);
    }

    public function evaluate(
        UserDTO $user,
        ?LeaveRequestTypeDTO $leaveType,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
    ): LeaveRequestSubmissionCheckDTO {
        if (null === $leaveType) {
            return new LeaveRequestSubmissionCheckDTO(
                workDays: 0,
                currentBalance: $user->currentLeaveBalance,
                affectsBalance: false,
                violation: LeaveRequestSubmissionViolationEnum::UnknownLeaveType,
            );
        }

        if ($endDate < $startDate) {
            return $this->rejected($user, $leaveType, LeaveRequestSubmissionViolationEnum::InvalidDateRange);
        }

        $now = $this->clock->now();
        $window = LeaveRequestSubmissionDateWindow::bounds($this->clock);
        if ($startDate < $window['from'] || $endDate > $window['to']) {
            return $this->rejected($user, $leaveType, LeaveRequestSubmissionViolationEnum::OutsideDateWindow);
        }

        if (!$leaveType->isAffectingBalance) {
            $workDays = $this->calculateWorkDays($user, $startDate, $endDate);

            return new LeaveRequestSubmissionCheckDTO(
                workDays: $workDays,
                currentBalance: $user->currentLeaveBalance,
                affectsBalance: false,
            );
        }

        $minNoticeDays = $this->appSettingsFacade->minNoticeDays();
        if ($minNoticeDays > 0) {
            $earliestAllowed = $now->setTime(0, 0)->modify(sprintf('+%d days', $minNoticeDays));
            if ($startDate < $earliestAllowed) {
                return $this->rejected($user, $leaveType, LeaveRequestSubmissionViolationEnum::MinNotice, $minNoticeDays);
            }
        }

        $workDays = $this->calculateWorkDays($user, $startDate, $endDate);

        $maxConsecutiveDays = $this->appSettingsFacade->maxConsecutiveDays();
        if ($maxConsecutiveDays > 0 && $workDays > $maxConsecutiveDays) {
            return new LeaveRequestSubmissionCheckDTO(
                workDays: $workDays,
                currentBalance: $user->currentLeaveBalance,
                affectsBalance: true,
                violation: LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays,
                limit: $maxConsecutiveDays,
            );
        }

        if ($workDays < 1) {
            return new LeaveRequestSubmissionCheckDTO(
                workDays: $workDays,
                currentBalance: $user->currentLeaveBalance,
                affectsBalance: true,
                violation: LeaveRequestSubmissionViolationEnum::NoWorkdays,
            );
        }

        if ($workDays > $user->currentLeaveBalance) {
            return new LeaveRequestSubmissionCheckDTO(
                workDays: $workDays,
                currentBalance: $user->currentLeaveBalance,
                affectsBalance: true,
                violation: LeaveRequestSubmissionViolationEnum::InsufficientBalance,
            );
        }

        return new LeaveRequestSubmissionCheckDTO(
            workDays: $workDays,
            currentBalance: $user->currentLeaveBalance,
            affectsBalance: true,
        );
    }

    private function calculateWorkDays(UserDTO $user, \DateTimeImmutable $startDate, \DateTimeImmutable $endDate): int
    {
        return $this->calculateWorkDaysHandler->handle(new CalculateWorkdaysQuery(
            startDate: $startDate,
            endDate: $endDate,
            userWorkingDays: $user->workingDays,
            holidayCalendarCountryCode: $user->calendarCountryCode,
            subdivisionCode: $user->subdivisionCode,
        ));
    }

    private function rejected(
        UserDTO $user,
        LeaveRequestTypeDTO $leaveType,
        LeaveRequestSubmissionViolationEnum $violation,
        ?int $limit = null,
    ): LeaveRequestSubmissionCheckDTO {
        return new LeaveRequestSubmissionCheckDTO(
            workDays: 0,
            currentBalance: $user->currentLeaveBalance,
            affectsBalance: $leaveType->isAffectingBalance,
            violation: $violation,
            limit: $limit,
        );
    }
}
