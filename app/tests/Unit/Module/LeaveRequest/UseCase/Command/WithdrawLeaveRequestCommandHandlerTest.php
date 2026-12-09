<?php

declare(strict_types=1);

use App\Module\LeaveRequest\Repository\LeaveRequestRepositoryInterface;
use App\Module\LeaveRequest\UseCase\Command\UpdateLeaveRequestWithBalanceCommandHandler;
use App\Module\LeaveRequest\UseCase\Command\WithdrawLeaveRequestCommandHandler;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Shared\Exception\LeaveRequestNotFoundException;
use App\Shared\Exception\LeaveRequestWithdrawalRejectedException;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;

beforeEach(function (): void {
    $this->repository = mock(LeaveRequestRepositoryInterface::class);
    $this->updateHandler = mock(UpdateLeaveRequestWithBalanceCommandHandler::class);
    $this->emailFacade = mock(EmailFacadeInterface::class);
    $this->handler = new WithdrawLeaveRequestCommandHandler(
        leaveRequestRepository: $this->repository,
        updateLeaveRequestWithBalanceHandler: $this->updateHandler,
        emailFacade: $this->emailFacade,
    );
});

it('withdraws a pending request, restores through the update handler with source and actor, and emails', function (): void {
    $request = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'user' => UserDTOFixture::create(['id' => 'actor-id']),
    ]);
    $command = new WithdrawLeaveRequestCommand(
        leaveRequestId: $request->id->toString(),
        actorUserId: 'actor-id',
        source: BalanceLedgerSourceEnum::Mcp,
    );

    $this->repository->expects('findById')->once()->with($request->id->toString())->andReturn($request);
    $this->updateHandler->expects('handle')->once()->withArgs(
        fn ($dto, BalanceLedgerSourceEnum $source, string $actorUserId): bool => $dto === $request
            && LeaveRequestStatusEnum::Withdrawn === $dto->status
            && BalanceLedgerSourceEnum::Mcp === $source
            && 'actor-id' === $actorUserId,
    )->andReturnTrue();
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->once()->with($request);

    expect($this->handler->handle($command))->toBe($request)
        ->and($request->status)->toBe(LeaveRequestStatusEnum::Withdrawn);
});

it('withdraws an approved request', function (): void {
    $request = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Approved,
        'user' => UserDTOFixture::create(['id' => 'actor-id']),
    ]);
    $command = new WithdrawLeaveRequestCommand($request->id->toString(), 'actor-id');

    $this->repository->expects('findById')->once()->andReturn($request);
    $this->updateHandler->expects('handle')->once()->with($request, BalanceLedgerSourceEnum::App, 'actor-id')->andReturnTrue();
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->once()->with($request);

    expect($this->handler->handle($command))->toBe($request);
});

it('rejects a missing request with NotFound', function (): void {
    $this->repository->expects('findById')->once()->with('missing-id')->andReturn(null);
    $this->updateHandler->expects('handle')->never();
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->never();

    try {
        $this->handler->handle(new WithdrawLeaveRequestCommand('missing-id', 'actor-id'));
    } catch (LeaveRequestWithdrawalRejectedException $exception) {
        expect($exception->violation)->toBe(LeaveRequestWithdrawalViolationEnum::NotFound);

        return;
    }

    test()->fail('Expected LeaveRequestWithdrawalRejectedException.');
});

it('rejects another user\'s request with NotOwner and changes nothing', function (): void {
    $request = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'user' => UserDTOFixture::create(['id' => 'owner-id']),
    ]);
    $this->repository->expects('findById')->once()->andReturn($request);
    $this->updateHandler->expects('handle')->never();
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->never();

    try {
        $this->handler->handle(new WithdrawLeaveRequestCommand($request->id->toString(), 'actor-id'));
    } catch (LeaveRequestWithdrawalRejectedException $exception) {
        expect($exception->violation)->toBe(LeaveRequestWithdrawalViolationEnum::NotOwner);

        return;
    }

    test()->fail('Expected LeaveRequestWithdrawalRejectedException.');
});

it('rejects a rejected, cancelled or withdrawn request with NotWithdrawable', function (LeaveRequestStatusEnum $status): void {
    $request = LeaveRequestDTOFixture::create([
        'status' => $status,
        'user' => UserDTOFixture::create(['id' => 'actor-id']),
    ]);
    $this->repository->expects('findById')->once()->andReturn($request);
    $this->updateHandler->expects('handle')->never();
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->never();

    try {
        $this->handler->handle(new WithdrawLeaveRequestCommand($request->id->toString(), 'actor-id'));
    } catch (LeaveRequestWithdrawalRejectedException $exception) {
        expect($exception->violation)->toBe(LeaveRequestWithdrawalViolationEnum::NotWithdrawable);

        return;
    }

    test()->fail('Expected LeaveRequestWithdrawalRejectedException.');
})->with([
    'rejected' => LeaveRequestStatusEnum::Rejected,
    'cancelled' => LeaveRequestStatusEnum::Cancelled,
    'withdrawn' => LeaveRequestStatusEnum::Withdrawn,
]);

it('reports StatusChanged and sends no email when the locked transition fails', function (): void {
    $request = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'user' => UserDTOFixture::create(['id' => 'actor-id']),
    ]);
    $this->repository->expects('findById')->once()->andReturn($request);
    $this->updateHandler->expects('handle')->once()->andReturnFalse();
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->never();

    try {
        $this->handler->handle(new WithdrawLeaveRequestCommand($request->id->toString(), 'actor-id'));
    } catch (LeaveRequestWithdrawalRejectedException $exception) {
        expect($exception->violation)->toBe(LeaveRequestWithdrawalViolationEnum::StatusChanged);

        return;
    }

    test()->fail('Expected LeaveRequestWithdrawalRejectedException.');
});

it('reports NotFound when the request disappears before the locked read', function (): void {
    $request = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'user' => UserDTOFixture::create(['id' => 'actor-id']),
    ]);
    $this->repository->expects('findById')->once()->andReturn($request);
    $this->updateHandler->expects('handle')->once()->andThrow(
        new LeaveRequestNotFoundException($request->id->toString()),
    );
    $this->emailFacade->expects('sendLeaveRequestWithdrawnEmail')->never();

    try {
        $this->handler->handle(new WithdrawLeaveRequestCommand($request->id->toString(), 'actor-id'));
    } catch (LeaveRequestWithdrawalRejectedException $exception) {
        expect($exception->violation)->toBe(LeaveRequestWithdrawalViolationEnum::NotFound);

        return;
    }

    test()->fail('Expected LeaveRequestWithdrawalRejectedException.');
});
