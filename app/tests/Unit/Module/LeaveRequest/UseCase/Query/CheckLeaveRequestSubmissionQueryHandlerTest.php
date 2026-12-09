<?php

declare(strict_types=1);

use App\Module\LeaveRequest\Repository\LeaveRequestTypeRepositoryInterface;
use App\Module\LeaveRequest\UseCase\Query\CalculateWorkDaysQueryHandler;
use App\Module\LeaveRequest\UseCase\Query\CheckLeaveRequestSubmissionQueryHandler;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\HolidayFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Tests\_fixtures\Shared\DTO\Holiday\PublicHolidayDTOFixture;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestTypeDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Symfony\Component\Clock\MockClock;

beforeEach(function (): void {
    $this->clock = new MockClock(new DateTimeImmutable('2026-06-15 10:00:00'));
    $this->userFacade = mock(UserFacadeInterface::class);
    $this->typeRepository = mock(LeaveRequestTypeRepositoryInterface::class);
    $this->settings = mock(AppSettingsFacadeInterface::class);
    $this->holidayFacade = mock(HolidayFacadeInterface::class);
    $this->holidayFacade->allows('getHolidayDaysForCountryBetweenDates')->andReturn([]);
    $this->calculator = new CalculateWorkDaysQueryHandler($this->holidayFacade);
    $this->user = UserDTOFixture::create([
        'id' => 'user-1',
        'workingDays' => [1, 2, 3, 4, 5],
        'calendarCountryCode' => 'DE',
        'currentLeaveBalance' => 20,
    ]);
    $this->balanceType = LeaveRequestTypeDTOFixture::create([
        'id' => Ramsey\Uuid\Uuid::fromString('11111111-1111-4111-8111-111111111111'),
        'isAffectingBalance' => true,
    ]);
    $this->nonBalanceType = LeaveRequestTypeDTOFixture::create([
        'id' => Ramsey\Uuid\Uuid::fromString('22222222-2222-4222-8222-222222222222'),
        'isAffectingBalance' => false,
    ]);
    $this->userFacade->allows('getUser')->andReturn($this->user);
    $this->typeRepository->allows('findById')->andReturnUsing(fn (string $id) => match ($id) {
        $this->balanceType->id->toString() => $this->balanceType,
        $this->nonBalanceType->id->toString() => $this->nonBalanceType,
        default => null,
    });
    $this->handler = new CheckLeaveRequestSubmissionQueryHandler(
        userFacade: $this->userFacade,
        leaveTypeRepository: $this->typeRepository,
        calculateWorkDaysHandler: $this->calculator,
        appSettingsFacade: $this->settings,
        clock: $this->clock,
    );
});

function configureSubmissionSettings(object $testCase, int $minNoticeDays = 0, int $maxConsecutiveDays = 0): void
{
    $testCase->settings->allows('minNoticeDays')->andReturn($minNoticeDays);
    $testCase->settings->allows('maxConsecutiveDays')->andReturn($maxConsecutiveDays);
}

function submissionCommand(object $testCase, string $typeId, string $start, string $end): SubmitLeaveRequestCommand
{
    return new SubmitLeaveRequestCommand(
        userId: $testCase->user->id,
        leaveTypeId: $typeId,
        startDate: new DateTimeImmutable($start),
        endDate: new DateTimeImmutable($end),
    );
}

it('rejects a start date inside the minimum notice window', function (): void {
    configureSubmissionSettings($this, minNoticeDays: 3);

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-17',
        '2026-06-18',
    ));

    expect($result->violation)->toBe(LeaveRequestSubmissionViolationEnum::MinNotice)
        ->and($result->limit)->toBe(3);
});

it('accepts a start date exactly at the minimum notice boundary', function (): void {
    configureSubmissionSettings($this, minNoticeDays: 3);

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-18',
        '2026-06-18',
    ));

    expect($result->isAllowed())->toBeTrue();
});

it('skips minimum notice when the setting is 0', function (): void {
    configureSubmissionSettings($this);
    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-10',
        '2026-06-10',
    ));

    expect($result->isAllowed())->toBeTrue();
});

it('skips balance rules for a non-balance leave type', function (): void {
    $this->user->currentLeaveBalance = 0;
    $this->settings->allows('minNoticeDays')->andReturn(30);

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->nonBalanceType->id->toString(),
        '2026-06-16',
        '2026-06-16',
    ));

    expect($result->isAllowed())->toBeTrue()
        ->and($result->affectsBalance)->toBeFalse()
        ->and($result->workDays)->toBe(1);
});

it('reports real workdays for an allowed non-balance leave type', function (): void {
    configureSubmissionSettings($this, minNoticeDays: 30, maxConsecutiveDays: 1);
    $this->user->currentLeaveBalance = 0;

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->nonBalanceType->id->toString(),
        '2026-06-16',
        '2026-06-18',
    ));

    expect($result->isAllowed())->toBeTrue()
        ->and($result->workDays)->toBe(3)
        ->and($result->affectsBalance)->toBeFalse();
});

it('passes the user holiday calendar and subdivision when calculating workdays', function (): void {
    $startDate = new DateTimeImmutable('2026-06-16');
    $endDate = new DateTimeImmutable('2026-06-18');
    $this->user->calendarCountryCode = 'DE';
    $this->user->subdivisionCode = 'DE-BY';
    $holidayFacade = mock(HolidayFacadeInterface::class);
    $holidayFacade->expects('getHolidayDaysForCountryBetweenDates')
        ->with($startDate, $endDate, 'DE', 'DE-BY')
        ->once()
        ->andReturn([
            PublicHolidayDTOFixture::create(['date' => new DateTimeImmutable('2026-06-17')]),
        ]);
    $handler = new CheckLeaveRequestSubmissionQueryHandler(
        userFacade: $this->userFacade,
        leaveTypeRepository: $this->typeRepository,
        calculateWorkDaysHandler: new CalculateWorkDaysQueryHandler($holidayFacade),
        appSettingsFacade: $this->settings,
        clock: $this->clock,
    );
    configureSubmissionSettings($this);
    $this->user->currentLeaveBalance = 10;

    $result = $handler->handle(new SubmitLeaveRequestCommand(
        userId: $this->user->id,
        leaveTypeId: $this->balanceType->id->toString(),
        startDate: $startDate,
        endDate: $endDate,
    ));

    expect($result->isAllowed())->toBeTrue()
        ->and($result->workDays)->toBe(2);
});

it('allows workdays equal to the maximum consecutive days', function (): void {
    configureSubmissionSettings($this, maxConsecutiveDays: 3);

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-06-18',
    ));

    expect($result->isAllowed())->toBeTrue();
});

it('rejects more workdays than the maximum consecutive days', function (): void {
    configureSubmissionSettings($this, maxConsecutiveDays: 5);

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-06-29',
    ));

    expect($result->violation)->toBe(LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays)
        ->and($result->limit)->toBe(5);
});

it('skips the maximum when the setting is 0', function (): void {
    $this->user->currentLeaveBalance = 40;
    configureSubmissionSettings($this);
    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-07-27',
    ));

    expect($result->isAllowed())->toBeTrue();
});

it('rejects a range with no workdays', function (): void {
    configureSubmissionSettings($this);
    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-20',
        '2026-06-21',
    ));

    expect($result->violation)->toBe(LeaveRequestSubmissionViolationEnum::NoWorkdays);
});

it('rejects a request larger than the current balance', function (): void {
    configureSubmissionSettings($this);
    $this->user->currentLeaveBalance = 1;

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-06-18',
    ));

    expect($result->violation)->toBe(LeaveRequestSubmissionViolationEnum::InsufficientBalance);
});

it('allows a request equal to the current balance', function (): void {
    configureSubmissionSettings($this);
    $this->user->currentLeaveBalance = 3;

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-06-18',
    ));

    expect($result->isAllowed())->toBeTrue()
        ->and($result->workDays)->toBe(3)
        ->and($result->currentBalance)->toBe(3);
});

it('rejects an end date before the start date for every leave type', function (string $typeId): void {
    $result = $this->handler->handle(submissionCommand($this, $typeId, '2026-06-18', '2026-06-17'));

    expect($result->violation)->toBe(LeaveRequestSubmissionViolationEnum::InvalidDateRange);
})->with(fn (): array => [
    'balance type' => [Ramsey\Uuid\Uuid::fromString('11111111-1111-4111-8111-111111111111')->toString()],
    'non-balance type' => [Ramsey\Uuid\Uuid::fromString('22222222-2222-4222-8222-222222222222')->toString()],
]);

it('rejects dates outside the window for every leave type before computing workdays', function (string $typeId, string $start, string $end, bool $allowed): void {
    if (!$allowed) {
        $holidayFacade = mock(HolidayFacadeInterface::class);
        $holidayFacade->expects('getHolidayDaysForCountryBetweenDates')->never();
        $handler = new CheckLeaveRequestSubmissionQueryHandler(
            userFacade: $this->userFacade,
            leaveTypeRepository: $this->typeRepository,
            calculateWorkDaysHandler: new CalculateWorkDaysQueryHandler($holidayFacade),
            appSettingsFacade: $this->settings,
            clock: $this->clock,
        );
    } else {
        $handler = $this->handler;
    }

    $result = $handler->handle(submissionCommand($this, $typeId, $start, $end));

    expect($result->isAllowed())->toBe($allowed)
        ->and($result->violation)->toBe($allowed ? null : LeaveRequestSubmissionViolationEnum::OutsideDateWindow);
})->with([
    'too early balance type' => ['11111111-1111-4111-8111-111111111111', '2024-12-31', '2024-12-31', false],
    'too late non-balance type' => ['22222222-2222-4222-8222-222222222222', '2028-01-01', '2028-01-01', false],
    'year 9999 balance type' => ['11111111-1111-4111-8111-111111111111', '9999-01-01', '9999-01-01', false],
    'window boundary non-balance type' => ['22222222-2222-4222-8222-222222222222', '2025-01-01', '2027-12-31', true],
]);

it('returns UnknownLeaveType for an unknown leave type id', function (): void {
    $result = $this->handler->handle(submissionCommand(
        $this,
        '33333333-3333-4333-8333-333333333333',
        '2026-06-16',
        '2026-06-16',
    ));

    expect($result->violation)->toBe(LeaveRequestSubmissionViolationEnum::UnknownLeaveType)
        ->and($result->affectsBalance)->toBeFalse();
});

it('throws a DomainException for an unknown user', function (): void {
    $userFacade = mock(UserFacadeInterface::class);
    $userFacade->expects('getUser')->with('user-1')->andReturn(null);
    $handler = new CheckLeaveRequestSubmissionQueryHandler(
        userFacade: $userFacade,
        leaveTypeRepository: $this->typeRepository,
        calculateWorkDaysHandler: $this->calculator,
        appSettingsFacade: $this->settings,
        clock: $this->clock,
    );

    $handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-06-16',
    ));
})->throws(DomainException::class, 'User "user-1" was not found.');

it('reports workdays, current balance and affectsBalance on an allowed check', function (): void {
    configureSubmissionSettings($this);
    $this->user->currentLeaveBalance = 10;

    $result = $this->handler->handle(submissionCommand(
        $this,
        $this->balanceType->id->toString(),
        '2026-06-16',
        '2026-06-18',
    ));

    expect($result->isAllowed())->toBeTrue()
        ->and($result->workDays)->toBe(3)
        ->and($result->currentBalance)->toBe(10)
        ->and($result->affectsBalance)->toBeTrue();
});
