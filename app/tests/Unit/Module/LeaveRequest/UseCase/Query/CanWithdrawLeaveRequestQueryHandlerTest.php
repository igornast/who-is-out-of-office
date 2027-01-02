<?php

declare(strict_types=1);

use App\Module\LeaveRequest\Service\LeaveRequestWithdrawalPolicy;
use App\Module\LeaveRequest\UseCase\Query\CanWithdrawLeaveRequestQueryHandler;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;

it('allows a withdrawal only when the policy reports no violation', function (?LeaveRequestWithdrawalViolationEnum $violation, bool $expected): void {
    $user = UserDTOFixture::create();
    $leaveRequest = LeaveRequestDTOFixture::create();
    $withdrawalPolicy = mock(LeaveRequestWithdrawalPolicy::class);
    $withdrawalPolicy->expects('violationFor')->once()->with($user->id, $leaveRequest)->andReturn($violation);

    expect(new CanWithdrawLeaveRequestQueryHandler($withdrawalPolicy)->handle($user, $leaveRequest))->toBe($expected);
})->with([
    'no violation' => [null, true],
    'already started' => [LeaveRequestWithdrawalViolationEnum::AlreadyStarted, false],
]);
