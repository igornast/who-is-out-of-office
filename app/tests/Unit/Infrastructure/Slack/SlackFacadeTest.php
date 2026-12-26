<?php

declare(strict_types=1);

use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\Enum\LeaveRequestDecisionViolationEnum;
use App\Infrastructure\Slack\Exception\LeaveRequestDecisionRefusedException;
use App\Infrastructure\Slack\SlackFacade;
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
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;

beforeEach(function (): void {
    $this->notifyNewLeaveRequestHandler = mock(NotifyNewLeaveRequestCommandHandler::class);
    $this->updateLeaveRequestWithNotificationHandler = mock(UpdateLeaveRequestWithInteractiveNotificationCommandHandler::class);
    $this->sendConfirmationToChannelHandler = mock(SendChangeConfirmationToAbsenceChannelCommandHandler::class);
    $this->sendDecisionRefusalHandler = mock(SendDecisionRefusalCommandHandler::class);
    $this->notifyUserLeaveRequestStatusChanged = mock(NotifyUserLeaveRequestStatusChangeCommandHandler::class);
    $this->weeklyNotificationHandler = mock(WeeklyDigestNotificationCommandHandler::class);
    $this->updateAutoApprovedSlackNotificationHandler = mock(UpdateAutoApprovedSlackNotificationCommandHandler::class);
    $this->syncSlackStatusesHandler = mock(SyncSlackStatusesCommandHandler::class);
    $this->storeSlackAdminTokenHandler = mock(StoreSlackAdminTokenCommandHandler::class);
    $this->revokeSlackAdminTokenHandler = mock(RevokeSlackAdminTokenCommandHandler::class);
    $this->hasSlackAdminTokenHandler = mock(HasSlackAdminTokenQueryHandler::class);

    $this->facade = new SlackFacade(
        slackEnabled: true,
        notifyNewLeaveRequestHandler: $this->notifyNewLeaveRequestHandler,
        updateLeaveRequestWithNotificationHandler: $this->updateLeaveRequestWithNotificationHandler,
        sendConfirmationToChannelHandler: $this->sendConfirmationToChannelHandler,
        sendDecisionRefusalHandler: $this->sendDecisionRefusalHandler,
        notifyUserLeaveRequestStatusChanged: $this->notifyUserLeaveRequestStatusChanged,
        weeklyNotificationHandler: $this->weeklyNotificationHandler,
        updateAutoApprovedSlackNotificationHandler: $this->updateAutoApprovedSlackNotificationHandler,
        syncSlackStatusesHandler: $this->syncSlackStatusesHandler,
        storeSlackAdminTokenHandler: $this->storeSlackAdminTokenHandler,
        revokeSlackAdminTokenHandler: $this->revokeSlackAdminTokenHandler,
        hasSlackAdminTokenHandler: $this->hasSlackAdminTokenHandler,
    );

    $this->disabledFacade = new SlackFacade(
        slackEnabled: false,
        notifyNewLeaveRequestHandler: $this->notifyNewLeaveRequestHandler,
        updateLeaveRequestWithNotificationHandler: $this->updateLeaveRequestWithNotificationHandler,
        sendConfirmationToChannelHandler: $this->sendConfirmationToChannelHandler,
        sendDecisionRefusalHandler: $this->sendDecisionRefusalHandler,
        notifyUserLeaveRequestStatusChanged: $this->notifyUserLeaveRequestStatusChanged,
        weeklyNotificationHandler: $this->weeklyNotificationHandler,
        updateAutoApprovedSlackNotificationHandler: $this->updateAutoApprovedSlackNotificationHandler,
        syncSlackStatusesHandler: $this->syncSlackStatusesHandler,
        storeSlackAdminTokenHandler: $this->storeSlackAdminTokenHandler,
        revokeSlackAdminTokenHandler: $this->revokeSlackAdminTokenHandler,
        hasSlackAdminTokenHandler: $this->hasSlackAdminTokenHandler,
    );
});

it('delegates notifyOnNewLeaveRequest to handler', function () {
    $dto = LeaveRequestDTOFixture::create();

    $this->notifyNewLeaveRequestHandler
        ->expects('handle')
        ->once()
        ->with($dto);

    $this->facade->notifyOnNewLeaveRequest($dto);
});

it('handles interactive notification and notifies user when not auto approved', function () {
    $interactiveDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: 'lr-1',
        channel: 'C123',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123',
    );
    $leaveRequestDTO = LeaveRequestDTOFixture::create(['isAutoApproved' => false]);

    $this->updateLeaveRequestWithNotificationHandler
        ->expects('handle')
        ->once()
        ->with($interactiveDTO)
        ->andReturn($leaveRequestDTO);

    $this->sendConfirmationToChannelHandler
        ->expects('handle')
        ->once()
        ->with($leaveRequestDTO, $interactiveDTO);

    $this->notifyUserLeaveRequestStatusChanged
        ->expects('handle')
        ->once()
        ->with($leaveRequestDTO);

    $result = $this->facade->handleInteractiveNotification($interactiveDTO);

    expect($result)->toBe($leaveRequestDTO);
});

it('handles interactive notification and skips user notification when auto approved', function () {
    $interactiveDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: 'lr-1',
        channel: 'C123',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123',
    );
    $leaveRequestDTO = LeaveRequestDTOFixture::create(['isAutoApproved' => true]);

    $this->updateLeaveRequestWithNotificationHandler
        ->expects('handle')
        ->once()
        ->with($interactiveDTO)
        ->andReturn($leaveRequestDTO);

    $this->sendConfirmationToChannelHandler
        ->expects('handle')
        ->once()
        ->with($leaveRequestDTO, $interactiveDTO);

    $this->notifyUserLeaveRequestStatusChanged
        ->shouldNotReceive('handle');

    $result = $this->facade->handleInteractiveNotification($interactiveDTO);

    expect($result)->toBe($leaveRequestDTO);
});

it('suppresses downstream notifications when the transition was already applied', function () {
    $interactiveDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Rejected,
        type: 'leave-request',
        identifier: 'lr-1',
        channel: 'C123',
        responseUrl: null,
        memberId: 'U123',
    );

    $this->updateLeaveRequestWithNotificationHandler
        ->expects('handle')
        ->once()
        ->with($interactiveDTO)
        ->andReturn(null);
    $this->sendConfirmationToChannelHandler->expects('handle')->never();
    $this->notifyUserLeaveRequestStatusChanged->expects('handle')->never();

    expect($this->facade->handleInteractiveNotification($interactiveDTO))->toBeNull();
});

it('tells the person why and notifies nobody else when a decision is refused', function () {
    $interactiveDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: 'lr-1',
        channel: 'C123',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123',
    );

    $this->updateLeaveRequestWithNotificationHandler
        ->expects('handle')
        ->once()
        ->with($interactiveDTO)
        ->andThrow(new LeaveRequestDecisionRefusedException(LeaveRequestDecisionViolationEnum::NotAllowed));
    $this->sendDecisionRefusalHandler
        ->expects('handle')
        ->once()
        ->with(LeaveRequestDecisionViolationEnum::NotAllowed, $interactiveDTO);
    $this->sendConfirmationToChannelHandler->expects('handle')->never();
    $this->notifyUserLeaveRequestStatusChanged->expects('handle')->never();

    expect($this->facade->handleInteractiveNotification($interactiveDTO))->toBeNull();
});

it('delegates notifyUserOnLeaveRequestChange to handler', function () {
    $dto = LeaveRequestDTOFixture::create();

    $this->notifyUserLeaveRequestStatusChanged
        ->expects('handle')
        ->once()
        ->with($dto);

    $this->facade->notifyUserOnLeaveRequestChange($dto);
});

it('delegates sendWeeklyDigestNotification to handler', function () {
    $this->weeklyNotificationHandler
        ->expects('handle')
        ->once();

    $this->facade->sendWeeklyDigestNotification();
});

it('delegates updateLeaveRequestNotificationAsAutoApproved to handler', function () {
    $dto = LeaveRequestDTOFixture::create();

    $this->updateAutoApprovedSlackNotificationHandler
        ->expects('handle')
        ->once()
        ->with($dto);

    $this->facade->updateLeaveRequestNotificationAsAutoApproved($dto);
});

it('delegates syncStatuses to the handler', function () {
    $this->syncSlackStatusesHandler->expects('handle')->once();
    $this->facade->syncStatuses();
});

it('delegates storeAdminToken to the handler', function () {
    $this->storeSlackAdminTokenHandler
        ->expects('handle')
        ->once()
        ->with('code', 'https://app.test/cb');
    $this->facade->storeAdminToken('code', 'https://app.test/cb');
});

it('delegates revokeAdminToken to the handler', function () {
    $this->revokeSlackAdminTokenHandler->expects('handle')->once();
    $this->facade->revokeAdminToken();
});

it('delegates hasAdminToken to the query handler', function () {
    $this->hasSlackAdminTokenHandler->expects('handle')->once()->andReturnTrue();

    expect($this->facade->hasAdminToken())->toBeTrue();
});

it('sends nothing when Slack is disabled', function (string $method, array $args): void {
    $handler = match ($method) {
        'notifyOnNewLeaveRequest' => $this->notifyNewLeaveRequestHandler,
        'notifyUserOnLeaveRequestChange' => $this->notifyUserLeaveRequestStatusChanged,
        'updateLeaveRequestNotificationAsAutoApproved' => $this->updateAutoApprovedSlackNotificationHandler,
        'sendWeeklyDigestNotification' => $this->weeklyNotificationHandler,
        'syncStatuses' => $this->syncSlackStatusesHandler,
    };

    $handler->expects('handle')->never();

    $this->disabledFacade->{$method}(...$args);
})->with([
    ['notifyOnNewLeaveRequest', [LeaveRequestDTOFixture::create()]],
    ['notifyUserOnLeaveRequestChange', [LeaveRequestDTOFixture::create()]],
    ['updateLeaveRequestNotificationAsAutoApproved', [LeaveRequestDTOFixture::create()]],
    ['sendWeeklyDigestNotification', []],
    ['syncStatuses', []],
]);

it('ignores an interactive notification when Slack is disabled', function (): void {
    $interactiveDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: 'lr-1',
        channel: 'C123',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123',
    );

    $this->updateLeaveRequestWithNotificationHandler->expects('handle')->never();
    $this->sendConfirmationToChannelHandler->expects('handle')->never();
    $this->sendDecisionRefusalHandler->expects('handle')->never();
    $this->notifyUserLeaveRequestStatusChanged->expects('handle')->never();

    expect($this->disabledFacade->handleInteractiveNotification($interactiveDTO))->toBeNull();
});

it('still revokes the admin token when Slack is disabled', function (): void {
    $this->revokeSlackAdminTokenHandler->expects('handle')->once();

    $this->disabledFacade->revokeAdminToken();
});
