<?php

declare(strict_types=1);

use App\Module\LeaveRequest\Service\LeaveRequestWithdrawalPolicy;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Symfony\Component\Clock\MockClock;

beforeEach(function (): void {
    $clock = new MockClock(new DateTimeImmutable('today 15:30'));
    $policy = new LeaveRequestWithdrawalPolicy($clock);

    $this->violationFor = fn (LeaveRequestStatusEnum $status, string $startDate, string $actorUserId = 'owner-id'): ?LeaveRequestWithdrawalViolationEnum => $policy->violationFor(
        $actorUserId,
        LeaveRequestDTOFixture::create([
            'status' => $status,
            'startDate' => $clock->now()->modify($startDate),
            'user' => UserDTOFixture::create(['id' => 'owner-id']),
        ]),
    );
});

it('allows approved leave to be withdrawn only before its start date', function (string $startDate, ?LeaveRequestWithdrawalViolationEnum $expected): void {
    expect(($this->violationFor)(LeaveRequestStatusEnum::Approved, $startDate))->toBe($expected);
})->with([
    'yesterday' => ['yesterday', LeaveRequestWithdrawalViolationEnum::AlreadyStarted],
    'today at midnight' => ['today', LeaveRequestWithdrawalViolationEnum::AlreadyStarted],
    'later today' => ['today 23:59:59', LeaveRequestWithdrawalViolationEnum::AlreadyStarted],
    'tomorrow at midnight' => ['tomorrow', null],
    'in a month' => ['+30 days', null],
]);

it('allows pending requests to be withdrawn whatever the start date', function (string $startDate): void {
    expect(($this->violationFor)(LeaveRequestStatusEnum::Pending, $startDate))->toBeNull();
})->with(['-30 days', 'today', '+30 days']);

it('reports finished requests as not withdrawable', function (LeaveRequestStatusEnum $status, string $startDate): void {
    expect(($this->violationFor)($status, $startDate))->toBe(LeaveRequestWithdrawalViolationEnum::NotWithdrawable);
})
    ->with([LeaveRequestStatusEnum::Rejected, LeaveRequestStatusEnum::Cancelled, LeaveRequestStatusEnum::Withdrawn])
    ->with(['-30 days', '+30 days']);

it('reports another user as not the owner before anything else', function (LeaveRequestStatusEnum $status): void {
    expect(($this->violationFor)($status, '-30 days', 'other-id'))->toBe(LeaveRequestWithdrawalViolationEnum::NotOwner);
})->with([LeaveRequestStatusEnum::Pending, LeaveRequestStatusEnum::Approved, LeaveRequestStatusEnum::Rejected]);
