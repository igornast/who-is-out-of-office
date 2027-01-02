<?php

declare(strict_types=1);

namespace App\Shared\Facade;

use App\Shared\DTO\Dashboard\DailyAbsenceSummaryDTO;
use App\Shared\DTO\Dashboard\DashboardStatsDTO;
use App\Shared\DTO\Dashboard\LeaveBalanceDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Query\CalculateWorkdaysQuery;

interface LeaveRequestFacadeInterface
{
    public function calculateWorkDays(CalculateWorkdaysQuery $query): int;

    public function getById(string $id): ?LeaveRequestDTO;

    public function canDecide(UserDTO $user, LeaveRequestDTO $leaveRequest): bool;

    public function canWithdraw(UserDTO $user, LeaveRequestDTO $leaveRequest): bool;

    public function getLeaveTypeById(string $id): ?LeaveRequestTypeDTO;

    public function updateAndRestoreBalanceIfNeeded(
        LeaveRequestDTO $leaveRequestDTO,
        BalanceLedgerSourceEnum $source = BalanceLedgerSourceEnum::App,
        ?string $actorUserId = null,
    ): bool;

    public function checkSubmission(SubmitLeaveRequestCommand $command): LeaveRequestSubmissionCheckDTO;

    public function submit(SubmitLeaveRequestCommand $command): LeaveRequestDTO;

    public function withdraw(WithdrawLeaveRequestCommand $command): LeaveRequestDTO;

    /**
     * @param LeaveRequestStatusEnum[] $statuses
     *
     * @return LeaveRequestDTO[]
     */
    public function getLeaveRequestsForDates(\DateTimeImmutable $startDate, \DateTimeImmutable $endDate, array $statuses): array;

    /**
     * @return LeaveRequestDTO[]
     */
    public function getPendingLeaveRequests(\DateTimeImmutable $createdBefore): array;

    /**
     * @param LeaveRequestStatusEnum[] $statuses
     *
     * @return array{string, LeaveRequestDTO[]}
     */
    public function getLeaveRequestsForDatesGroupedByUserId(\DateTimeImmutable $startDate, \DateTimeImmutable $endDate, array $statuses): array;

    /**
     * @param LeaveRequestStatusEnum[]|null $status
     *
     * @return LeaveRequestDTO[]
     */
    public function getLeaveRequestsForUser(string $userId, ?array $status): array;

    /**
     * @param string[]|null $userIds
     *
     * @return LeaveRequestDTO[]
     */
    public function getUpcomingLeaveRequests(?array $userIds = null): array;

    public function remove(LeaveRequestDTO $leaveRequestDTO): void;

    /**
     * @param string[]|null $userIds
     *
     * @return LeaveRequestDTO[]
     */
    public function findOnLeaveToday(?array $userIds = null): array;

    /**
     * @param string[]|null $userIds
     */
    public function countOnLeaveToday(?array $userIds = null): int;

    /**
     * @param string[]|null $userIds
     */
    public function countAbsencesThisWeek(?array $userIds = null): int;

    /**
     * @param string[]|null $userIds
     */
    public function countAllPendingRequests(?array $userIds = null): int;

    /**
     * @param string[]|null $userIds
     */
    public function getDashboardStats(?array $userIds = null): DashboardStatsDTO;

    /**
     * @return DailyAbsenceSummaryDTO[]
     */
    public function getDailyAbsenceSummary(?\DateTimeImmutable $weekStart = null): array;

    /**
     * @return LeaveBalanceDTO[]
     */
    public function getLeaveBalancesPerType(string $userId, \DateTimeImmutable $periodStart): array;

    /**
     * @param string[]|null $userIds
     *
     * @return LeaveRequestDTO[]
     */
    public function getRecentLeaveRequests(int $limit = 5, ?array $userIds = null): array;

    /**
     * @param string[]|null $userIds
     */
    public function countAllRequests(?array $userIds = null): int;

    /**
     * @return LeaveRequestTypeDTO[]
     */
    public function getAllLeaveTypes(): array;

    /**
     * @return LeaveRequestDTO[]
     */
    public function findApprovedActiveNotSynced(): array;

    /**
     * @return LeaveRequestDTO[]
     */
    public function findSyncedNeedingClear(): array;

    public function markExternalStatusSynced(string $leaveRequestId, bool $synced): void;

    /**
     * @param list<string>                 $userIds
     * @param list<LeaveRequestStatusEnum> $statuses
     *
     * @return LeaveRequestDTO[]
     */
    public function getLeaveRequestsForUsersBetween(array $userIds, array $statuses, \DateTimeImmutable $startDate, \DateTimeImmutable $endDate): array;
}
