<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest;

use App\Module\LeaveRequest\UseCase\Command\MarkExternalStatusSyncedCommandHandler;
use App\Module\LeaveRequest\UseCase\Command\RemoveLeaveRequestCommandHandler;
use App\Module\LeaveRequest\UseCase\Command\SubmitLeaveRequestCommandHandler;
use App\Module\LeaveRequest\UseCase\Command\UpdateLeaveRequestWithBalanceCommandHandler;
use App\Module\LeaveRequest\UseCase\Command\WithdrawLeaveRequestCommandHandler;
use App\Module\LeaveRequest\UseCase\Query\CalculateWorkDaysQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CanDecideLeaveRequestQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CanWithdrawLeaveRequestQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CheckLeaveRequestSubmissionQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CountAbsencesThisWeekQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetAllLeaveTypesQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CountAllPendingRequestsQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CountOnLeaveTodayQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\FindApprovedActiveNotSyncedQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\FindSyncedNeedingClearQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\FindOnLeaveTodayQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveRequestQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetDailyAbsenceSummaryQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveBalancesPerTypeQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CountAllRequestsQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetDashboardStatsQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveRequestsForDatesGroupedByUserIdQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveRequestsForDatesQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveRequestsForUserQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveTypeQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetPendingLeaveRequestsQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetRecentLeaveRequestsQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetLeaveRequestsForUsersBetweenQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\GetUpcomingLeaveRequestsQueryHandler;
use App\Shared\DTO\Dashboard\DashboardStatsDTO;
use App\Shared\DTO\Dashboard\LeaveBalanceDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Query\CalculateWorkdaysQuery;

final class LeaveRequestFacade implements LeaveRequestFacadeInterface
{
    public function __construct(
        private readonly CalculateWorkDaysQueryHandler $getCalculateWorkDaysHandler,
        private readonly GetLeaveRequestsForUserQueryHandler $getLeaveRequestsHandler,
        private readonly GetLeaveRequestQueryHandler $getLeaveRequestHandler,
        private readonly GetLeaveTypeQueryHandler $getLeaveTypeHandler,
        private readonly GetUpcomingLeaveRequestsQueryHandler $getUpcomingLeaveRequestsHandler,
        private readonly CheckLeaveRequestSubmissionQueryHandler $checkLeaveRequestSubmissionHandler,
        private readonly SubmitLeaveRequestCommandHandler $submitLeaveRequestCommandHandler,
        private readonly WithdrawLeaveRequestCommandHandler $withdrawLeaveRequestCommandHandler,
        private readonly GetLeaveRequestsForDatesQueryHandler $getLeaveRequestForDatesHandler,
        private readonly GetLeaveRequestsForDatesGroupedByUserIdQueryHandler $getLeaveRequestForDatesGroupedByUserIdHandler,
        private readonly RemoveLeaveRequestCommandHandler $removeRequestHandler,
        private readonly GetPendingLeaveRequestsQueryHandler $getPendingLeaveRequestsHandler,
        private readonly FindOnLeaveTodayQueryHandler $findOnLeaveTodayHandler,
        private readonly CountOnLeaveTodayQueryHandler $countOnLeaveTodayHandler,
        private readonly CountAbsencesThisWeekQueryHandler $countAbsencesThisWeekHandler,
        private readonly CountAllPendingRequestsQueryHandler $countAllPendingRequestsHandler,
        private readonly GetDashboardStatsQueryHandler $getDashboardStatsHandler,
        private readonly GetDailyAbsenceSummaryQueryHandler $getDailyAbsenceSummaryHandler,
        private readonly GetLeaveBalancesPerTypeQueryHandler $getLeaveBalancesPerTypeHandler,
        private readonly GetRecentLeaveRequestsQueryHandler $getRecentLeaveRequestsHandler,
        private readonly CountAllRequestsQueryHandler $countAllRequestsHandler,
        private readonly UpdateLeaveRequestWithBalanceCommandHandler $updateLeaveRequestWithBalanceHandler,
        private readonly GetAllLeaveTypesQueryHandler $getAllLeaveTypesHandler,
        private readonly FindApprovedActiveNotSyncedQueryHandler $findApprovedActiveNotSyncedHandler,
        private readonly FindSyncedNeedingClearQueryHandler $findSyncedNeedingClearHandler,
        private readonly MarkExternalStatusSyncedCommandHandler $markExternalStatusSyncedHandler,
        private readonly GetLeaveRequestsForUsersBetweenQueryHandler $forUsersBetweenHandler,
        private readonly CanDecideLeaveRequestQueryHandler $canDecideLeaveRequestHandler,
        private readonly CanWithdrawLeaveRequestQueryHandler $canWithdrawLeaveRequestHandler,
    ) {
    }

    public function calculateWorkDays(CalculateWorkdaysQuery $query): int
    {
        return $this->getCalculateWorkDaysHandler->handle($query);
    }

    /**
     * @param LeaveRequestStatusEnum[]|null $status
     *
     * @return LeaveRequestDTO[]
     */
    public function getLeaveRequestsForUser(string $userId, ?array $status): array
    {
        return $this->getLeaveRequestsHandler->handle($userId, $status ?? []);
    }

    /**
     * @return LeaveRequestDTO[]
     */
    public function getUpcomingLeaveRequests(?array $userIds = null): array
    {
        return $this->getUpcomingLeaveRequestsHandler->handle($userIds);
    }

    public function getById(string $id): ?LeaveRequestDTO
    {
        return $this->getLeaveRequestHandler->handle($id);
    }

    public function canDecide(UserDTO $user, LeaveRequestDTO $leaveRequest): bool
    {
        return $this->canDecideLeaveRequestHandler->handle($user, $leaveRequest);
    }

    public function canWithdraw(UserDTO $user, LeaveRequestDTO $leaveRequest): bool
    {
        return $this->canWithdrawLeaveRequestHandler->handle($user, $leaveRequest);
    }

    public function getLeaveTypeById(string $id): ?LeaveRequestTypeDTO
    {
        return $this->getLeaveTypeHandler->handle($id);
    }

    public function updateAndRestoreBalanceIfNeeded(
        LeaveRequestDTO $leaveRequestDTO,
        BalanceLedgerSourceEnum $source = BalanceLedgerSourceEnum::App,
        ?string $actorUserId = null,
    ): bool {
        return $this->updateLeaveRequestWithBalanceHandler->handle($leaveRequestDTO, $source, $actorUserId);
    }

    public function checkSubmission(SubmitLeaveRequestCommand $command): LeaveRequestSubmissionCheckDTO
    {
        return $this->checkLeaveRequestSubmissionHandler->handle($command);
    }

    public function submit(SubmitLeaveRequestCommand $command): LeaveRequestDTO
    {
        return $this->submitLeaveRequestCommandHandler->handle($command);
    }

    public function withdraw(WithdrawLeaveRequestCommand $command): LeaveRequestDTO
    {
        return $this->withdrawLeaveRequestCommandHandler->handle($command);
    }

    /**
     * @param LeaveRequestStatusEnum[] $statuses
     *
     * @return LeaveRequestDTO[]
     */
    public function getLeaveRequestsForDates(\DateTimeImmutable $startDate, \DateTimeImmutable $endDate, array $statuses): array
    {
        return $this->getLeaveRequestForDatesHandler->handle($startDate, $endDate, $statuses);
    }

    /**
     * @return LeaveRequestDTO[]
     */
    public function getPendingLeaveRequests(\DateTimeImmutable $createdBefore): array
    {
        return $this->getPendingLeaveRequestsHandler->handle($createdBefore);
    }

    /**
     * @param LeaveRequestStatusEnum[] $statuses
     *
     * @return array{string, LeaveRequestDTO[]}
     */
    public function getLeaveRequestsForDatesGroupedByUserId(\DateTimeImmutable $startDate, \DateTimeImmutable $endDate, array $statuses): array
    {
        return $this->getLeaveRequestForDatesGroupedByUserIdHandler->handle($startDate, $endDate, $statuses);
    }

    public function remove(LeaveRequestDTO $leaveRequestDTO): void
    {
        $this->removeRequestHandler->handle($leaveRequestDTO);
    }

    /**
     * @return LeaveRequestDTO[]
     */
    public function findOnLeaveToday(?array $userIds = null): array
    {
        return $this->findOnLeaveTodayHandler->handle($userIds);
    }

    public function countOnLeaveToday(?array $userIds = null): int
    {
        return $this->countOnLeaveTodayHandler->handle($userIds);
    }

    public function countAbsencesThisWeek(?array $userIds = null): int
    {
        return $this->countAbsencesThisWeekHandler->handle($userIds);
    }

    public function countAllPendingRequests(?array $userIds = null): int
    {
        return $this->countAllPendingRequestsHandler->handle($userIds);
    }

    public function getDashboardStats(?array $userIds = null): DashboardStatsDTO
    {
        return $this->getDashboardStatsHandler->handle($userIds);
    }

    /**
     * @return \App\Shared\DTO\Dashboard\DailyAbsenceSummaryDTO[]
     */
    public function getDailyAbsenceSummary(?\DateTimeImmutable $weekStart = null): array
    {
        return $this->getDailyAbsenceSummaryHandler->handle($weekStart);
    }

    /**
     * @return LeaveBalanceDTO[]
     */
    public function getLeaveBalancesPerType(string $userId, \DateTimeImmutable $periodStart): array
    {
        return $this->getLeaveBalancesPerTypeHandler->handle($userId, $periodStart);
    }

    /**
     * @return LeaveRequestDTO[]
     */
    public function getRecentLeaveRequests(int $limit = 5, ?array $userIds = null): array
    {
        return $this->getRecentLeaveRequestsHandler->handle($limit, $userIds);
    }

    public function countAllRequests(?array $userIds = null): int
    {
        return $this->countAllRequestsHandler->handle($userIds);
    }

    /**
     * @return LeaveRequestTypeDTO[]
     */
    public function getAllLeaveTypes(): array
    {
        return $this->getAllLeaveTypesHandler->handle();
    }

    /**
     * @return LeaveRequestDTO[]
     */
    public function findApprovedActiveNotSynced(): array
    {
        return $this->findApprovedActiveNotSyncedHandler->handle();
    }

    /**
     * @return LeaveRequestDTO[]
     */
    public function findSyncedNeedingClear(): array
    {
        return $this->findSyncedNeedingClearHandler->handle();
    }

    public function markExternalStatusSynced(string $leaveRequestId, bool $synced): void
    {
        $this->markExternalStatusSyncedHandler->handle($leaveRequestId, $synced);
    }

    /**
     * @param list<string>                 $userIds
     * @param list<LeaveRequestStatusEnum> $statuses
     *
     * @return LeaveRequestDTO[]
     */
    public function getLeaveRequestsForUsersBetween(array $userIds, array $statuses, \DateTimeImmutable $startDate, \DateTimeImmutable $endDate): array
    {
        return $this->forUsersBetweenHandler->handle($userIds, $statuses, $startDate, $endDate);
    }
}
