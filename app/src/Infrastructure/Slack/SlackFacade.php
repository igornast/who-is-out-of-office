<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack;

use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\Exception\LeaveRequestDecisionRefusedException;
use App\Infrastructure\Slack\UseCase\Command\NotifyNewLeaveRequestCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\NotifyUserLeaveRequestStatusChangeCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\RevokeSlackAdminTokenCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\SendChangeConfirmationToAbsenceChannelCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\SendDecisionRefusalCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\StoreSlackAdminTokenCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\SyncSlackStatusesCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\UpdateAutoApprovedSlackNotificationCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\UpdateLeaveRequestWithInteractiveNotificationCommandHandler;
use App\Infrastructure\Slack\UseCase\Command\WeeklyDigestNotificationCommandHandler;
use App\Infrastructure\Slack\UseCase\Query\HasSlackAdminTokenQueryHandler;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Facade\SlackFacadeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SlackFacade implements SlackFacadeInterface
{
    public function __construct(
        #[Autowire(param: 'slack.enabled')]
        private readonly bool $slackEnabled,
        private readonly NotifyNewLeaveRequestCommandHandler $notifyNewLeaveRequestHandler,
        private readonly UpdateLeaveRequestWithInteractiveNotificationCommandHandler $updateLeaveRequestWithNotificationHandler,
        private readonly SendChangeConfirmationToAbsenceChannelCommandHandler $sendConfirmationToChannelHandler,
        private readonly SendDecisionRefusalCommandHandler $sendDecisionRefusalHandler,
        private readonly NotifyUserLeaveRequestStatusChangeCommandHandler $notifyUserLeaveRequestStatusChanged,
        private readonly WeeklyDigestNotificationCommandHandler $weeklyNotificationHandler,
        private readonly UpdateAutoApprovedSlackNotificationCommandHandler $updateAutoApprovedSlackNotificationHandler,
        private readonly SyncSlackStatusesCommandHandler $syncSlackStatusesHandler,
        private readonly StoreSlackAdminTokenCommandHandler $storeSlackAdminTokenHandler,
        private readonly RevokeSlackAdminTokenCommandHandler $revokeSlackAdminTokenHandler,
        private readonly HasSlackAdminTokenQueryHandler $hasSlackAdminTokenHandler,
    ) {
    }

    public function notifyOnNewLeaveRequest(LeaveRequestDTO $leaveRequestDTO): void
    {
        if (!$this->slackEnabled) {
            return;
        }

        $this->notifyNewLeaveRequestHandler->handle($leaveRequestDTO);
    }

    public function handleInteractiveNotification(InteractiveNotificationDTO $interactiveNotificationDTO): ?LeaveRequestDTO
    {
        if (!$this->slackEnabled) {
            return null;
        }

        try {
            $leaveRequestDTO = $this->updateLeaveRequestWithNotificationHandler->handle($interactiveNotificationDTO);
        } catch (LeaveRequestDecisionRefusedException $exception) {
            $this->sendDecisionRefusalHandler->handle($exception->violation, $interactiveNotificationDTO);

            return null;
        }

        if (null === $leaveRequestDTO) {
            return null;
        }

        $this->sendConfirmationToChannelHandler->handle($leaveRequestDTO, $interactiveNotificationDTO);

        if (true !== $leaveRequestDTO->isAutoApproved) {
            $this->notifyUserLeaveRequestStatusChanged->handle($leaveRequestDTO);
        }

        return $leaveRequestDTO;
    }

    public function notifyUserOnLeaveRequestChange(LeaveRequestDTO $leaveRequestDTO): void
    {
        if (!$this->slackEnabled) {
            return;
        }

        $this->notifyUserLeaveRequestStatusChanged->handle($leaveRequestDTO);
    }

    public function sendWeeklyDigestNotification(): void
    {
        if (!$this->slackEnabled) {
            return;
        }

        $this->weeklyNotificationHandler->handle();
    }

    public function updateLeaveRequestNotificationAsAutoApproved(LeaveRequestDTO $leaveRequestDTO): void
    {
        if (!$this->slackEnabled) {
            return;
        }

        $this->updateAutoApprovedSlackNotificationHandler->handle($leaveRequestDTO);
    }

    public function syncStatuses(): void
    {
        if (!$this->slackEnabled) {
            return;
        }

        $this->syncSlackStatusesHandler->handle();
    }

    public function storeAdminToken(string $code, string $redirectUri): void
    {
        $this->storeSlackAdminTokenHandler->handle($code, $redirectUri);
    }

    public function revokeAdminToken(): void
    {
        $this->revokeSlackAdminTokenHandler->handle();
    }

    public function hasAdminToken(): bool
    {
        return $this->hasSlackAdminTokenHandler->handle();
    }
}
