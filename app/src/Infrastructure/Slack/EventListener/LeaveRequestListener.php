<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\EventListener;

use App\Infrastructure\Slack\Exception\SlackNotificationPersistenceException;
use App\Module\LeaveRequest\Event\LeaveRequestSavedEvent;
use App\Shared\Facade\SlackFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(LeaveRequestSavedEvent::class)]
class LeaveRequestListener
{
    /**
     * @param \Closure(): SlackFacadeInterface $slackFacade
     */
    public function __construct(
        #[AutowireServiceClosure(SlackFacadeInterface::class)]
        private readonly \Closure $slackFacade,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(LeaveRequestSavedEvent $event): void
    {
        try {
            ($this->slackFacade)()->notifyOnNewLeaveRequest($event->leaveRequestDTO);
        } catch (SlackNotificationPersistenceException $exception) {
            $this->logger->error('[SLACK][NOTIFY]: Failed to save new leave request notification after sending.', [
                'leave_request_id' => $event->leaveRequestDTO->id->toString(),
                'exception' => $exception->getMessage(),
            ]);
        } catch (\Throwable $exception) {
            $this->logger->error('[SLACK][NOTIFY]: Failed to send new leave request notification.', [
                'leave_request_id' => $event->leaveRequestDTO->id->toString(),
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
