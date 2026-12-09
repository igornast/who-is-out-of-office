<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\NewLeaveRequestDTO;
use App\Module\Admin\Validator\HasWorkdaysAndBalance;
use App\Module\Admin\Validator\HasWorkdaysAndBalanceValidator;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTOFixture;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestTypeDTOFixture;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

beforeEach(function (): void {
    $this->security = mock(Security::class);
    $this->leaveRequestFacade = mock(LeaveRequestFacadeInterface::class);
    $this->user = new User(
        id: Uuid::uuid4(),
        firstName: 'John',
        lastName: 'Doe',
        email: 'john@whoisooo.app',
        password: 'hashed',
        workingDays: [1, 2, 3, 4, 5],
        currentLeaveBalance: 20,
    );
    $this->security->allows('getUser')->andReturn($this->user);
    $this->leaveType = LeaveRequestTypeDTOFixture::create(['isAffectingBalance' => true]);
    $this->constraint = new HasWorkdaysAndBalance();
    $this->context = mock(ExecutionContextInterface::class);
    $this->validator = new HasWorkdaysAndBalanceValidator(
        security: $this->security,
        leaveRequestFacade: $this->leaveRequestFacade,
        clock: new MockClock(new DateTimeImmutable('2026-06-15 10:00:00')),
    );
});

function setupLeaveRequestFormContext(object $testCase, mixed $leaveType): void
{
    $dto = new NewLeaveRequestDTO(leaveType: $leaveType);
    $parentForm = mock(FormInterface::class);
    $parentForm->allows('getData')->andReturn($dto);
    $form = mock(FormInterface::class);
    $form->allows('getParent')->andReturn($parentForm);
    $testCase->context->allows('getObject')->andReturn($form);
}

it('throws UnexpectedTypeException when leaveType is not a LeaveRequestTypeDTO', function (): void {
    setupLeaveRequestFormContext($this, null);

    $this->validator->validateInContext(
        ['start' => new DateTimeImmutable(), 'end' => new DateTimeImmutable()],
        $this->constraint,
        $this->context,
    );
})->throws(Symfony\Component\Validator\Exception\UnexpectedTypeException::class);

it('ignores an empty value', function (mixed $value): void {
    $this->context->expects('buildViolation')->never();

    $this->validator->validateInContext($value, $this->constraint, $this->context);
})->with([
    'null' => [null],
    'empty string' => [''],
]);

it('throws UnexpectedTypeException when the constraint is not HasWorkdaysAndBalance', function (): void {
    $this->validator->validateInContext(
        ['start' => new DateTimeImmutable(), 'end' => new DateTimeImmutable()],
        new Symfony\Component\Validator\Constraints\NotBlank(),
        $this->context,
    );
})->throws(Symfony\Component\Validator\Exception\UnexpectedTypeException::class);

it('throws UnexpectedValueException when the value is not a date range', function (): void {
    $this->validator->validateInContext('2026-01-01', $this->constraint, $this->context);
})->throws(Symfony\Component\Validator\Exception\UnexpectedValueException::class);

it('throws UnexpectedValueException when the range has no end date', function (): void {
    $this->validator->validateInContext(['start' => new DateTimeImmutable()], $this->constraint, $this->context);
})->throws(Symfony\Component\Validator\Exception\UnexpectedValueException::class);

it('throws AccessDeniedHttpException when nobody is authenticated', function (): void {
    $security = mock(Security::class);
    $security->allows('getUser')->andReturn(null);
    $validator = new HasWorkdaysAndBalanceValidator($security, $this->leaveRequestFacade, new MockClock(new DateTimeImmutable('2026-06-15 10:00:00')));

    $validator->validateInContext(
        ['start' => new DateTimeImmutable(), 'end' => new DateTimeImmutable()],
        $this->constraint,
        $this->context,
    );
})->throws(Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);

it('maps each violation to the matching constraint message', function (LeaveRequestSubmissionViolationEnum $violation, string $message, ?int $limit): void {
    setupLeaveRequestFormContext($this, $this->leaveType);
    $check = new LeaveRequestSubmissionCheckDTO(
        in_array($violation, [
            LeaveRequestSubmissionViolationEnum::MinNotice,
            LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays,
        ], true) ? 7 : 3,
        1,
        true,
        $violation,
        $limit,
    );
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn($check);

    $builder = mock(ConstraintViolationBuilderInterface::class);
    $parameter = match ($violation) {
        LeaveRequestSubmissionViolationEnum::MinNotice,
        LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays => ['{{ days }}', '3'],
        LeaveRequestSubmissionViolationEnum::OutsideDateWindow => ['%from%', '2025-01-01'],
        default => null,
    };
    if (null === $parameter) {
        $builder->expects('setParameter')->never();
    } else {
        $builder->expects('setParameter')->with(...$parameter)->once()->andReturn($builder);
        if (LeaveRequestSubmissionViolationEnum::OutsideDateWindow === $violation) {
            $builder->expects('setParameter')->with('%to%', '2027-12-31')->once()->andReturn($builder);
        }
    }
    $builder->expects('addViolation')->once();
    $this->context->expects('buildViolation')->with($message)->once()->andReturn($builder);

    $this->validator->validateInContext(
        ['start' => new DateTimeImmutable('2026-06-16'), 'end' => new DateTimeImmutable('2026-06-18')],
        $this->constraint,
        $this->context,
    );
})->with([
    'min notice' => [LeaveRequestSubmissionViolationEnum::MinNotice, 'Leave requests must be submitted at least {{ days }} days in advance.', 3],
    'max consecutive days' => [LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays, 'Leave requests cannot exceed {{ days }} consecutive workdays.', 3],
    'no workdays' => [LeaveRequestSubmissionViolationEnum::NoWorkdays, 'The selected range does not include any workdays.', null],
    'insufficient balance' => [LeaveRequestSubmissionViolationEnum::InsufficientBalance, 'leave_request.validation.insufficient_balance', null],
    'invalid date range' => [LeaveRequestSubmissionViolationEnum::InvalidDateRange, 'leave_request.validation.invalid_date_range', null],
    'outside date window' => [LeaveRequestSubmissionViolationEnum::OutsideDateWindow, 'leave_request.validation.outside_date_window', null],
    'unknown leave type' => [LeaveRequestSubmissionViolationEnum::UnknownLeaveType, 'The selected range does not include any workdays.', null],
]);

it('adds no violation when the check allows the request', function (): void {
    setupLeaveRequestFormContext($this, $this->leaveType);
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        LeaveRequestSubmissionCheckDTOFixture::create(),
    );
    $this->context->expects('buildViolation')->never();

    $this->validator->validateInContext(
        ['start' => new DateTimeImmutable('2026-06-16'), 'end' => new DateTimeImmutable('2026-06-18')],
        $this->constraint,
        $this->context,
    );
});

it('builds the check command from the logged-in user and the form DTO', function (): void {
    setupLeaveRequestFormContext($this, $this->leaveType);
    $start = new DateTimeImmutable('2026-06-16');
    $end = new DateTimeImmutable('2026-06-18');
    $this->leaveRequestFacade->expects('checkSubmission')->once()->withArgs(
        fn (SubmitLeaveRequestCommand $command): bool => $command->userId === $this->user->id->toString()
            && $command->leaveTypeId === $this->leaveType->id->toString()
            && $command->startDate == $start
            && $command->endDate == $end
            && BalanceLedgerSourceEnum::App === $command->source,
    )->andReturn(new LeaveRequestSubmissionCheckDTO(3, 20, true));
    $this->context->expects('buildViolation')->never();

    $this->validator->validateInContext(['start' => $start, 'end' => $end], $this->constraint, $this->context);
});
