<?php

declare(strict_types=1);

use App\Infrastructure\Slack\EventListener\LeaveRequestListener;
use App\Infrastructure\Slack\Exception\SlackNotificationPersistenceException;
use App\Module\LeaveRequest\Event\LeaveRequestSavedEvent;
use App\Shared\Facade\SlackFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use Psr\Log\LoggerInterface;

beforeEach(function (): void {
    $this->slackFacadeMock = mock(SlackFacadeInterface::class);
    $this->slackFacade = fn (): SlackFacadeInterface => $this->slackFacadeMock;
    $this->logger = mock(LoggerInterface::class);

    $this->listener = new LeaveRequestListener(
        slackFacade: $this->slackFacade,
        logger: $this->logger,
    );
});

it('notifies slack on new leave request', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create();
    $event = new LeaveRequestSavedEvent($leaveRequestDTO);

    $this->slackFacadeMock
        ->expects('notifyOnNewLeaveRequest')
        ->once()
        ->with($leaveRequestDTO);

    ($this->listener)($event);
});

it('logs and swallows slack facade resolution failures', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create();
    $event = new LeaveRequestSavedEvent($leaveRequestDTO);
    $exception = new RuntimeException('Slack transport failed.');

    $this->slackFacade = static function () use ($exception): SlackFacadeInterface {
        throw $exception;
    };
    $this->listener = new LeaveRequestListener(
        slackFacade: $this->slackFacade,
        logger: $this->logger,
    );

    $this->logger
        ->expects('error')
        ->once()
        ->with(
            '[SLACK][NOTIFY]: Failed to send new leave request notification.',
            [
                'leave_request_id' => $leaveRequestDTO->id->toString(),
                'exception' => $exception->getMessage(),
            ],
        );

    ($this->listener)($event);
});

it('logs and swallows slack notification failures', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create();
    $event = new LeaveRequestSavedEvent($leaveRequestDTO);
    $exception = new RuntimeException('Slack transport failed.');

    $this->slackFacadeMock
        ->expects('notifyOnNewLeaveRequest')
        ->once()
        ->with($leaveRequestDTO)
        ->andThrow($exception);
    $this->logger
        ->expects('error')
        ->once()
        ->with(
            '[SLACK][NOTIFY]: Failed to send new leave request notification.',
            [
                'leave_request_id' => $leaveRequestDTO->id->toString(),
                'exception' => $exception->getMessage(),
            ],
        );

    ($this->listener)($event);
});

it('logs and swallows notification persistence failures after sending', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create();
    $event = new LeaveRequestSavedEvent($leaveRequestDTO);
    $exception = new SlackNotificationPersistenceException(new RuntimeException('Notification persistence failed.'));

    $this->slackFacadeMock
        ->expects('notifyOnNewLeaveRequest')
        ->once()
        ->with($leaveRequestDTO)
        ->andThrow($exception);
    $this->logger
        ->expects('error')
        ->once()
        ->with(
            '[SLACK][NOTIFY]: Failed to save new leave request notification after sending.',
            [
                'leave_request_id' => $leaveRequestDTO->id->toString(),
                'exception' => $exception->getMessage(),
            ],
        );

    ($this->listener)($event);
});

it('does not log when slack notification succeeds', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create();
    $event = new LeaveRequestSavedEvent($leaveRequestDTO);

    $this->slackFacadeMock
        ->expects('notifyOnNewLeaveRequest')
        ->once()
        ->with($leaveRequestDTO);
    $this->logger->expects('error')->never();

    ($this->listener)($event);
});
