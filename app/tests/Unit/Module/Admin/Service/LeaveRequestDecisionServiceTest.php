<?php

declare(strict_types=1);

use App\Module\Admin\Service\LeaveRequestDecisionService;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;

beforeEach(function (): void {
    $this->leaveRequestFacade = mock(LeaveRequestFacadeInterface::class);
    $this->emailFacade = mock(EmailFacadeInterface::class);
    $this->service = new LeaveRequestDecisionService($this->leaveRequestFacade, $this->emailFacade);
    $this->approver = UserDTOFixture::create();
    $this->leaveRequest = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);
});

dataset('decisions', [
    'approve' => ['approve', LeaveRequestStatusEnum::Approved, 'sendLeaveRequestApprovedEmail'],
    'reject' => ['reject', LeaveRequestStatusEnum::Rejected, 'sendLeaveRequestRejectedEmail'],
]);

it('applies the decision and emails the employee', function (string $method, LeaveRequestStatusEnum $status, string $emailMethod): void {
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->withArgs(fn ($dto, $source, $actorUserId): bool => $this->leaveRequest === $dto
            && $status === $dto->status
            && $this->approver === $dto->approvedBy
            && BalanceLedgerSourceEnum::App === $source
            && $this->approver->id === $actorUserId)
        ->andReturn(true);
    $this->emailFacade->expects($emailMethod)->once()->with($this->leaveRequest);

    expect($this->service->{$method}($this->leaveRequest, $this->approver))->toBeTrue();
})->with('decisions');

it('sends no email when the status change was not applied', function (string $method, LeaveRequestStatusEnum $status, string $emailMethod): void {
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->once()->andReturn(false);
    $this->emailFacade->expects($emailMethod)->never();

    expect($this->service->{$method}($this->leaveRequest, $this->approver))->toBeFalse();
})->with('decisions');
