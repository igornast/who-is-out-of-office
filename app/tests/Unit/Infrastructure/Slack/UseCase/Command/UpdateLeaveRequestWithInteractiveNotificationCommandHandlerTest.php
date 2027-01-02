<?php

declare(strict_types=1);

use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\Enum\LeaveRequestDecisionViolationEnum;
use App\Infrastructure\Slack\Exception\LeaveRequestDecisionRefusedException;
use App\Infrastructure\Slack\UseCase\Command\UpdateLeaveRequestWithInteractiveNotificationCommandHandler;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\RoleEnum;
use App\Shared\Exception\MalformedIdException;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestTypeDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    $this->leaveRequestFacade = mock(LeaveRequestFacadeInterface::class);
    $this->userFacade = mock(UserFacadeInterface::class);

    $this->handler = new UpdateLeaveRequestWithInteractiveNotificationCommandHandler(
        leaveRequestFacade: $this->leaveRequestFacade,
        userFacade: $this->userFacade
    );
});

it('rejects a malformed leave request id before it reads anything', function (): void {
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: '1',
        channel: 'C1234567890',
        responseUrl: null,
        memberId: 'U123456',
    );
    $this->leaveRequestFacade->expects('getById')->never();

    expect(fn () => $this->handler->handle($notificationDTO))->toThrow(MalformedIdException::class);
});

it('throws exception when leave request not found', function () {
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: '123e4567-e89b-12d3-a456-426614174000',
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with('123e4567-e89b-12d3-a456-426614174000')
        ->andReturn(null);

    expect(fn () => $this->handler->handle($notificationDTO))
        ->toThrow(RuntimeException::class, 'Leave request with id "123e4567-e89b-12d3-a456-426614174000" not found');
});

it('updates leave request with approved status and approver', function () {
    $approver = UserDTOFixture::create([
        'id' => 'approver-123',
        'slackMemberId' => 'U123456',
        'roles' => [RoleEnum::Admin->value],
    ]);

    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('123e4567-e89b-12d3-a456-426614174000'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
        'workDays' => 5,
    ]);

    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with($leaveRequestDTO->id->toString())
        ->andReturn($leaveRequestDTO);

    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->with('U123456')
        ->andReturn($approver);

    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);

    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->with($leaveRequestDTO, BalanceLedgerSourceEnum::Slack, $approver->id)
        ->andReturn(true);

    $result = $this->handler->handle($notificationDTO);

    expect($result->status)
        ->toBe(LeaveRequestStatusEnum::Approved)
        ->and($result->approvedBy)->toBe($approver);
});

it('retains a rejected leave request and restores its blocked days', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('987e6543-e21b-12d3-a456-426614174999'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
        'workDays' => 10,
        'leaveType' => LeaveRequestTypeDTOFixture::create(['isAffectingBalance' => true]),
    ]);

    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Rejected,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $approver = UserDTOFixture::create([
        'slackMemberId' => 'U123456',
        'roles' => [RoleEnum::Admin->value],
    ]);

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with($leaveRequestDTO->id->toString())
        ->andReturn($leaveRequestDTO);

    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->with('U123456')
        ->andReturn($approver);

    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);

    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->with($leaveRequestDTO, BalanceLedgerSourceEnum::Slack, $approver->id)
        ->andReturn(true);

    $this->leaveRequestFacade->shouldNotReceive('remove');
    $this->userFacade->shouldNotReceive('recordBalanceChange');

    $result = $this->handler->handle($notificationDTO);

    expect($result->status)
        ->toBe(LeaveRequestStatusEnum::Rejected);
});

it('retains a cancelled leave request and restores its blocked days', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('111e2222-e33b-44d5-a666-777777777777'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
        'workDays' => 7,
        'leaveType' => LeaveRequestTypeDTOFixture::create(['isAffectingBalance' => true]),
    ]);

    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Cancelled,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $approver = UserDTOFixture::create([
        'slackMemberId' => 'U123456',
        'roles' => [RoleEnum::Admin->value],
    ]);

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with($leaveRequestDTO->id->toString())
        ->andReturn($leaveRequestDTO);

    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->with('U123456')
        ->andReturn($approver);

    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);

    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->with($leaveRequestDTO, BalanceLedgerSourceEnum::Slack, $approver->id)
        ->andReturn(true);

    $this->leaveRequestFacade->shouldNotReceive('remove');
    $this->userFacade->shouldNotReceive('recordBalanceChange');

    $result = $this->handler->handle($notificationDTO);

    expect($result->status)
        ->toBe(LeaveRequestStatusEnum::Cancelled)
        ->and($result->approvedBy)->toBe($approver);
});

it('returns no transition when already withdrawn', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('222e3333-e44b-55d6-a777-888888888888'),
        'status' => LeaveRequestStatusEnum::Withdrawn,
        'approvedBy' => null,
    ]);

    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with($leaveRequestDTO->id->toString())
        ->andReturn($leaveRequestDTO);

    $approver = UserDTOFixture::create(['roles' => [RoleEnum::Admin->value]]);

    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->with('U123456')
        ->andReturn($approver);

    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);

    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->never();

    $this->leaveRequestFacade
        ->expects('update')
        ->never();

    $this->leaveRequestFacade
        ->expects('remove')
        ->never();

    $result = $this->handler->handle($notificationDTO);

    expect($result)->toBeNull();
});

it('returns no transition when already rejected', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('333e4444-e55b-66d7-a888-999999999999'),
        'status' => LeaveRequestStatusEnum::Rejected,
        'approvedBy' => null,
    ]);

    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with($leaveRequestDTO->id->toString())
        ->andReturn($leaveRequestDTO);

    $approver = UserDTOFixture::create(['roles' => [RoleEnum::Admin->value]]);

    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->with('U123456')
        ->andReturn($approver);

    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);

    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->never();

    $this->leaveRequestFacade
        ->expects('update')
        ->never();

    $this->leaveRequestFacade
        ->expects('remove')
        ->never();

    $result = $this->handler->handle($notificationDTO);

    expect($result)->toBeNull();
});

it('returns an auto approved request for the existing confirmation flow', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('555e6666-e77b-88d9-a000-111111111111'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
        'isAutoApproved' => true,
    ]);

    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/test',
        memberId: 'U123456'
    );

    $this->leaveRequestFacade
        ->expects('getById')
        ->once()
        ->with($leaveRequestDTO->id->toString())
        ->andReturn($leaveRequestDTO);

    $approver = UserDTOFixture::create(['roles' => [RoleEnum::Admin->value]]);

    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->with('U123456')
        ->andReturn($approver);

    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);

    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->never();

    $this->leaveRequestFacade
        ->expects('update')
        ->never();

    $this->leaveRequestFacade
        ->expects('remove')
        ->never();

    $result = $this->handler->handle($notificationDTO);

    expect($result)->toBe($leaveRequestDTO);
});

it('returns no transition when the locked status was already changed', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Rejected,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: null,
        memberId: 'U123456',
    );

    $approver = UserDTOFixture::create(['roles' => [RoleEnum::Admin->value]]);

    $this->leaveRequestFacade->expects('getById')->once()->andReturn($leaveRequestDTO);
    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->once()
        ->andReturn($approver);
    $this->leaveRequestFacade
        ->expects('canDecide')
        ->once()
        ->with($approver, $leaveRequestDTO)
        ->andReturn(true);
    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->andReturn(false);

    expect($this->handler->handle($notificationDTO))->toBeNull();
});

it('refuses a decision by someone who may not decide', function (
    ?string $memberId,
    ?UserDTO $decider,
    LeaveRequestDecisionViolationEnum $violation,
) {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: null,
        memberId: $memberId,
    );

    $this->leaveRequestFacade->expects('getById')->once()->andReturn($leaveRequestDTO);
    $this->userFacade
        ->expects('getUserBySlackMemberId')
        ->times(null === $memberId ? 0 : 1)
        ->andReturn($decider);
    $this->leaveRequestFacade
        ->expects('canDecide')
        ->times(LeaveRequestDecisionViolationEnum::NotAllowed === $violation ? 1 : 0)
        ->with($decider, $leaveRequestDTO)
        ->andReturn(false);
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->never();

    expect(fn () => $this->handler->handle($notificationDTO))
        ->toThrow(function (LeaveRequestDecisionRefusedException $exception) use ($violation): void {
            expect($exception->violation)->toBe($violation);
        })
        ->and($leaveRequestDTO->status)->toBe(LeaveRequestStatusEnum::Pending)
        ->and($leaveRequestDTO->approvedBy)->toBeNull();
})->with([
    'no member id' => [
        null,
        null,
        LeaveRequestDecisionViolationEnum::NotLinked,
    ],
    'no matching user' => [
        'U123456',
        null,
        LeaveRequestDecisionViolationEnum::NotLinked,
    ],
    'inactive admin' => [
        'U123456',
        UserDTOFixture::create(['roles' => [RoleEnum::Admin->value], 'isActive' => false]),
        LeaveRequestDecisionViolationEnum::Inactive,
    ],
    'user who may not decide' => [
        'U123456',
        UserDTOFixture::create(),
        LeaveRequestDecisionViolationEnum::NotAllowed,
    ],
]);

it('lets a manager decide on a direct report\'s request', function () {
    $manager = UserDTOFixture::create(['id' => 'manager-123', 'roles' => [RoleEnum::Manager->value]]);
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
        'user' => UserDTOFixture::create(['managerId' => 'manager-123']),
    ]);
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: null,
        memberId: 'U123456',
    );

    $this->leaveRequestFacade->expects('getById')->once()->andReturn($leaveRequestDTO);
    $this->userFacade->expects('getUserBySlackMemberId')->once()->with('U123456')->andReturn($manager);
    $this->leaveRequestFacade->expects('canDecide')->once()->with($manager, $leaveRequestDTO)->andReturn(true);
    $this->leaveRequestFacade
        ->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->with($leaveRequestDTO, BalanceLedgerSourceEnum::Slack, $manager->id)
        ->andReturn(true);

    $result = $this->handler->handle($notificationDTO);

    expect($result->status)
        ->toBe(LeaveRequestStatusEnum::Approved)
        ->and($result->approvedBy)->toBe($manager);
});

it('refuses before looking at an auto approved or closed request', function (
    LeaveRequestStatusEnum $status,
    bool $isAutoApproved,
) {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'status' => $status,
        'approvedBy' => null,
        'isAutoApproved' => $isAutoApproved,
    ]);
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: $leaveRequestDTO->id->toString(),
        channel: 'C1234567890',
        responseUrl: null,
        memberId: 'U123456',
    );

    $decider = UserDTOFixture::create();

    $this->leaveRequestFacade->expects('getById')->once()->andReturn($leaveRequestDTO);
    $this->userFacade->expects('getUserBySlackMemberId')->once()->andReturn($decider);
    $this->leaveRequestFacade->expects('canDecide')->once()->with($decider, $leaveRequestDTO)->andReturn(false);
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->never();

    expect(fn () => $this->handler->handle($notificationDTO))
        ->toThrow(function (LeaveRequestDecisionRefusedException $exception): void {
            expect($exception->violation)->toBe(LeaveRequestDecisionViolationEnum::NotAllowed);
        });
})->with([
    'auto approved' => [LeaveRequestStatusEnum::Approved, true],
    'rejected' => [LeaveRequestStatusEnum::Rejected, false],
    'cancelled' => [LeaveRequestStatusEnum::Cancelled, false],
    'withdrawn' => [LeaveRequestStatusEnum::Withdrawn, false],
]);
