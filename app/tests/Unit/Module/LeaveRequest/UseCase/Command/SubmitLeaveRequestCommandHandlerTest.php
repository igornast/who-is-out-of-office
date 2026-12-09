<?php

declare(strict_types=1);

use App\Module\LeaveRequest\UseCase\Command\SaveLeaveRequestCommandHandler;
use App\Module\LeaveRequest\UseCase\Command\SubmitLeaveRequestCommandHandler;
use App\Module\LeaveRequest\UseCase\Query\CheckLeaveRequestSubmissionQueryHandler;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Exception\LeaveRequestSubmissionRejectedException;
use App\Shared\Handler\LeaveRequest\Command\SaveLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestTypeDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;

beforeEach(function (): void {
    $this->checkHandler = mock(CheckLeaveRequestSubmissionQueryHandler::class);
    $this->saveHandler = mock(SaveLeaveRequestCommandHandler::class);
    $this->userFacade = mock(App\Shared\Facade\UserFacadeInterface::class);
    $this->leaveTypeRepository = mock(App\Module\LeaveRequest\Repository\LeaveRequestTypeRepositoryInterface::class);
    $this->user = UserDTOFixture::create(['id' => 'user-1']);
    $this->leaveType = LeaveRequestTypeDTOFixture::create();
    $this->command = new SubmitLeaveRequestCommand(
        userId: 'user-1',
        leaveTypeId: $this->leaveType->id->toString(),
        startDate: new DateTimeImmutable('2026-06-16'),
        endDate: new DateTimeImmutable('2026-06-18'),
        source: BalanceLedgerSourceEnum::Mcp,
    );
    $this->handler = new SubmitLeaveRequestCommandHandler(
        checkSubmissionHandler: $this->checkHandler,
        saveLeaveRequestHandler: $this->saveHandler,
        userFacade: $this->userFacade,
        leaveTypeRepository: $this->leaveTypeRepository,
    );
});

it('saves an allowed request with the computed workdays and the command source', function (): void {
    $this->userFacade->expects('getUser')->once()->with('user-1')->andReturn($this->user);
    $this->leaveTypeRepository->expects('findById')->once()->with($this->leaveType->id->toString())->andReturn($this->leaveType);
    $this->checkHandler->expects('evaluate')->once()->with(
        $this->user,
        $this->leaveType,
        $this->command->startDate,
        $this->command->endDate,
    )->andReturn(
        new LeaveRequestSubmissionCheckDTO(workDays: 3, currentBalance: 10, affectsBalance: true),
    );
    $expected = LeaveRequestDTOFixture::create();
    $this->saveHandler->expects('handle')->once()->withArgs(function (SaveLeaveRequestCommand $saveCommand, int $workDays): bool {
        expect($saveCommand->source)->toBe(BalanceLedgerSourceEnum::Mcp)
            ->and($saveCommand->userDTO->id)->toBe('user-1')
            ->and($saveCommand->leaveRequestTypeDTO)->toBe($this->leaveType)
            ->and($workDays)->toBe(3);

        return true;
    })->andReturn($expected);

    expect($this->handler->handle($this->command))->toBe($expected);
});

it('throws LeaveRequestSubmissionRejectedException and saves nothing on a violation', function (): void {
    $this->userFacade->expects('getUser')->once()->with('user-1')->andReturn($this->user);
    $this->leaveTypeRepository->expects('findById')->once()->with($this->leaveType->id->toString())->andReturn($this->leaveType);
    $this->checkHandler->expects('evaluate')->once()->with(
        $this->user,
        $this->leaveType,
        $this->command->startDate,
        $this->command->endDate,
    )->andReturn(
        new LeaveRequestSubmissionCheckDTO(
            workDays: 3,
            currentBalance: 10,
            affectsBalance: true,
            violation: LeaveRequestSubmissionViolationEnum::MinNotice,
            limit: 3,
        ),
    );
    $this->saveHandler->expects('handle')->never();

    try {
        $this->handler->handle($this->command);
    } catch (LeaveRequestSubmissionRejectedException $exception) {
        expect($exception->violation)->toBe(LeaveRequestSubmissionViolationEnum::MinNotice)
            ->and($exception->limit)->toBe(3);

        return;
    }

    test()->fail('Expected LeaveRequestSubmissionRejectedException.');
});

it('rejects an unknown leave type without saving', function (): void {
    $this->userFacade->expects('getUser')->once()->with('user-1')->andReturn($this->user);
    $this->leaveTypeRepository->expects('findById')->once()->with($this->leaveType->id->toString())->andReturn(null);
    $this->checkHandler->expects('evaluate')->once()->with(
        $this->user,
        null,
        $this->command->startDate,
        $this->command->endDate,
    )->andReturn(new LeaveRequestSubmissionCheckDTO(
        workDays: 0,
        currentBalance: 10,
        affectsBalance: false,
        violation: LeaveRequestSubmissionViolationEnum::UnknownLeaveType,
    ));
    $this->saveHandler->expects('handle')->never();

    expect(fn () => $this->handler->handle($this->command))
        ->toThrow(LeaveRequestSubmissionRejectedException::class);
});

it('throws a DomainException for an unknown user before loading the leave type', function (): void {
    $this->userFacade->expects('getUser')->once()->with('user-1')->andReturn(null);
    $this->leaveTypeRepository->expects('findById')->never();
    $this->checkHandler->expects('evaluate')->never();

    expect(fn () => $this->handler->handle($this->command))
        ->toThrow(DomainException::class);
});

it('submits a non-balance request with its computed workdays', function (): void {
    $nonBalanceType = LeaveRequestTypeDTOFixture::create(['isAffectingBalance' => false]);
    $this->command = new SubmitLeaveRequestCommand(
        userId: 'user-1',
        leaveTypeId: $nonBalanceType->id->toString(),
        startDate: new DateTimeImmutable('2026-06-16'),
        endDate: new DateTimeImmutable('2026-06-18'),
    );
    $this->userFacade->expects('getUser')->once()->with('user-1')->andReturn($this->user);
    $this->leaveTypeRepository->expects('findById')->once()->with($nonBalanceType->id->toString())->andReturn($nonBalanceType);
    $this->checkHandler->expects('evaluate')->once()->with(
        $this->user,
        $nonBalanceType,
        $this->command->startDate,
        $this->command->endDate,
    )->andReturn(new LeaveRequestSubmissionCheckDTO(workDays: 3, currentBalance: 0, affectsBalance: false));
    $expected = LeaveRequestDTOFixture::create();
    $this->saveHandler->expects('handle')->once()->withArgs(fn (SaveLeaveRequestCommand $saveCommand, int $workDays): bool => 3 === $workDays
        && $saveCommand->leaveRequestTypeDTO === $nonBalanceType)->andReturn($expected);

    expect($this->handler->handle($this->command))->toBe($expected);
});
