<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\Twig\Components\LeaveRequestForm;
use App\Shared\DTO\Holiday\PublicHolidayDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Facade\HolidayFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestTypeDTOFixture;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTOFixture;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

beforeEach(function (): void {
    $this->user = new User(
        id: Uuid::uuid4(),
        firstName: 'John',
        lastName: 'Doe',
        email: 'john@whoisooo.app',
        password: 'hashed',
        workingDays: [1, 2, 3, 4, 5],
        currentLeaveBalance: 20,
    );

    $this->leaveRequestFacade = mock(LeaveRequestFacadeInterface::class);
    $this->leaveRequestFacade->shouldReceive('getLeaveRequestsForUser')->andReturn([])->byDefault();
    $this->holidayFacade = mock(HolidayFacadeInterface::class);
    $this->holidayFacade->shouldReceive('getHolidayDaysForCountryBetweenDates')->andReturn([])->byDefault();
    $this->translationCalls = [];
    $this->translator = mock(TranslatorInterface::class);
    $this->translator->allows('trans')->andReturnUsing(function (string $id, array $parameters = [], string $domain = 'messages'): string {
        $this->translationCalls[] = [$id, $parameters, $domain];

        return $id;
    });

    $this->balanceLeaveType = LeaveRequestTypeDTOFixture::create([
        'isAffectingBalance' => true,
        'name' => 'Vacation',
    ]);

    $form = mock(FormInterface::class);
    $form->allows('createView')->andReturn(mock(FormView::class));
    $formFactory = mock(FormFactoryInterface::class);
    $formFactory->allows('create')->andReturn($form);

    $token = mock(TokenInterface::class);
    $token->allows('getUser')->andReturn($this->user);
    $tokenStorage = mock(TokenStorageInterface::class);
    $tokenStorage->allows('getToken')->andReturn($token);

    $authChecker = mock(AuthorizationCheckerInterface::class);

    $container = mock(ContainerInterface::class);
    $container->allows('has')->with('serializer')->andReturn(false);
    $container->allows('has')->andReturn(true);
    $container->allows('get')->with('form.factory')->andReturn($formFactory);
    $container->allows('get')->with('security.token_storage')->andReturn($tokenStorage);
    $container->allows('get')->with('security.authorization_checker')->andReturn($authChecker);

    $this->component = new LeaveRequestForm(
        translator: $this->translator,
        leaveRequestFacade: $this->leaveRequestFacade,
        holidayFacade: $this->holidayFacade,
    );
    $this->component->setContainer($container);
    $this->component->leaveType = $this->balanceLeaveType->id->toString();
});

it('shows warning and disables submit when start date violates minNoticeDays', function (): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        LeaveRequestSubmissionCheckDTOFixture::create([
            'violation' => LeaveRequestSubmissionViolationEnum::MinNotice,
            'limit' => 5,
        ]),
    );

    $startDate = new DateTimeImmutable('+1 day');
    $this->component->formValues = [
        'leaveType' => $this->balanceLeaveType->id->toString(),
        'dateRange' => sprintf('%s to %s', $startDate->format('Y-m-d'), $startDate->modify('+2 days')->format('Y-m-d')),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeTrue()
        ->and($this->component->infoBox)->toContain('minNoticeBox')
        ->and($this->component->infoBox)->toContain('min_notice_box')
        ->and($this->translationCalls)->toContain(['leave_request.new.min_notice_box', ['%days%' => 5], 'admin']);
});

it('shows warning and disables submit when workdays exceed maxConsecutiveDays', function (): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        LeaveRequestSubmissionCheckDTOFixture::create([
            'violation' => LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays,
            'limit' => 5,
        ]),
    );

    $startDate = new DateTimeImmutable('+10 days');
    $endDate = $startDate->modify('+14 days');
    $this->component->formValues = [
        'leaveType' => $this->balanceLeaveType->id->toString(),
        'dateRange' => sprintf('%s to %s', $startDate->format('Y-m-d'), $endDate->format('Y-m-d')),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeTrue()
        ->and($this->component->infoBox)->toContain('maxConsecutiveBox')
        ->and($this->component->infoBox)->toContain('max_consecutive_box')
        ->and($this->translationCalls)->toContain(['leave_request.new.max_consecutive_box', ['%days%' => 5], 'admin']);
});

it('renders the info box and enables submit for an allowed check', function (): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        new LeaveRequestSubmissionCheckDTO(3, 12, true),
    );

    $startDate = new DateTimeImmutable('+5 days');
    $endDate = $startDate->modify('+3 days');
    $this->component->formValues = [
        'leaveType' => $this->balanceLeaveType->id->toString(),
        'dateRange' => sprintf('%s to %s', $startDate->format('Y-m-d'), $endDate->format('Y-m-d')),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeFalse()
        ->and($this->component->infoBox)->toContain('id="infoBox"')
        ->and($this->component->infoBox)->toContain('leave_request.new.info_box')
        ->and($this->translationCalls)->toContain(['leave_request.new.info_box', ['%workdays%' => 3, '%remaining%' => 9], 'admin']);
});

it('disables submit and clears info box when dateRange is empty', function (): void {
    $this->component->formValues = ['leaveType' => $this->balanceLeaveType->id->toString(), 'dateRange' => ''];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeTrue()
        ->and($this->component->infoBox)->toBe('');
});

it('disables submit when leaveType is null and dateRange is provided', function (): void {
    $this->component->leaveType = null;
    $startDate = new DateTimeImmutable('+5 days');
    $this->component->formValues = [
        'dateRange' => $startDate->format('Y-m-d'),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeTrue()
        ->and($this->component->infoBox)->toBe('');
});

it('enables submit when leaveType ID does not resolve to a known type', function (): void {
    $this->component->leaveType = 'non-existent-uuid';
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        new LeaveRequestSubmissionCheckDTO(0, 20, false, LeaveRequestSubmissionViolationEnum::UnknownLeaveType),
    );

    $startDate = new DateTimeImmutable('+5 days');
    $this->component->formValues = [
        'leaveType' => 'non-existent-uuid',
        'dateRange' => sprintf('%s to %s', $startDate->format('Y-m-d'), $startDate->modify('+2 days')->format('Y-m-d')),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeFalse()
        ->and($this->component->infoBox)->toBe('');
});

it('enables submit immediately when leave type does not affect balance', function (): void {
    $nonBalanceLeaveType = LeaveRequestTypeDTOFixture::create([
        'isAffectingBalance' => false,
        'name' => 'Remote Work',
    ]);
    $this->component->leaveType = $nonBalanceLeaveType->id->toString();
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        new LeaveRequestSubmissionCheckDTO(2, 20, false),
    );

    $startDate = new DateTimeImmutable('+5 days');
    $this->component->formValues = [
        'leaveType' => $nonBalanceLeaveType->id->toString(),
        'dateRange' => sprintf('%s to %s', $startDate->format('Y-m-d'), $startDate->modify('+2 days')->format('Y-m-d')),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeFalse()
        ->and($this->component->infoBox)->toBe('');
});

it('shows no balance warning and disables submit when remaining balance is negative', function (): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        new LeaveRequestSubmissionCheckDTO(25, 12, true, LeaveRequestSubmissionViolationEnum::InsufficientBalance),
    );

    $startDate = new DateTimeImmutable('+5 days');
    $endDate = $startDate->modify('+10 days');
    $this->component->formValues = [
        'leaveType' => $this->balanceLeaveType->id->toString(),
        'dateRange' => sprintf('%s to %s', $startDate->format('Y-m-d'), $endDate->format('Y-m-d')),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeTrue()
        ->and($this->component->infoBox)->toContain('id="noBalanceBox"')
        ->and($this->component->infoBox)->toContain('no_balance_box')
        ->and($this->translationCalls)->toContain(['leave_request.new.no_balance_box', ['%remaining%' => 12], 'admin']);
});

it('renders the zero-workday info box with submit enabled for NoWorkdays', function (): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        new LeaveRequestSubmissionCheckDTO(0, 12, true, LeaveRequestSubmissionViolationEnum::NoWorkdays),
    );

    $startDate = new DateTimeImmutable('+5 days');
    $this->component->formValues = [
        'dateRange' => $startDate->format('Y-m-d'),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeFalse()
        ->and($this->component->infoBox)->toContain('id="infoBox"')
        ->and($this->component->infoBox)->toContain('leave_request.new.info_box')
        ->and($this->translationCalls)->toContain(['leave_request.new.info_box', ['%workdays%' => 0, '%remaining%' => 12], 'admin']);
});

it('disables submit without a box for date violations regardless of balance impact', function (LeaveRequestSubmissionViolationEnum $violation, bool $affectsBalance): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->andReturn(
        new LeaveRequestSubmissionCheckDTO(0, 20, $affectsBalance, $violation),
    );

    $this->component->formValues = [
        'dateRange' => '2024-01-01 to 2024-01-02',
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeTrue()
        ->and($this->component->infoBox)->toBe('');
})->with([
    'invalid date range affecting balance' => [LeaveRequestSubmissionViolationEnum::InvalidDateRange, true],
    'invalid date range not affecting balance' => [LeaveRequestSubmissionViolationEnum::InvalidDateRange, false],
    'outside date window affecting balance' => [LeaveRequestSubmissionViolationEnum::OutsideDateWindow, true],
    'outside date window not affecting balance' => [LeaveRequestSubmissionViolationEnum::OutsideDateWindow, false],
]);

it('passes the current user, leave type, range and app source to submission check', function (): void {
    $startDate = new DateTimeImmutable('2026-12-10');
    $endDate = new DateTimeImmutable('2026-12-12');
    $submittedCommand = null;

    $this->leaveRequestFacade->expects('checkSubmission')->once()->withArgs(
        function (SubmitLeaveRequestCommand $command) use (&$submittedCommand): bool {
            $submittedCommand = $command;

            return true;
        },
    )->andReturn(new LeaveRequestSubmissionCheckDTO(2, 12, true));

    $this->component->formValues = [
        'dateRange' => '2026-12-10 to 2026-12-12',
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($submittedCommand)->toBeInstanceOf(SubmitLeaveRequestCommand::class)
        ->and($submittedCommand->userId)->toBe($this->user->id->toString())
        ->and($submittedCommand->leaveTypeId)->toBe($this->component->leaveType)
        ->and($submittedCommand->startDate->format('Y-m-d'))->toBe($startDate->format('Y-m-d'))
        ->and($submittedCommand->endDate->format('Y-m-d'))->toBe($endDate->format('Y-m-d'))
        ->and($submittedCommand->source)->toBe(BalanceLedgerSourceEnum::App);
});

it('treats single date selection as same start and end date', function (): void {
    $this->leaveRequestFacade->expects('checkSubmission')->once()->withArgs(
        fn (SubmitLeaveRequestCommand $command): bool => $command->startDate == $command->endDate,
    )->andReturn(new LeaveRequestSubmissionCheckDTO(1, 20, true));

    $startDate = new DateTimeImmutable('+5 days');
    $this->component->formValues = [
        'leaveType' => $this->balanceLeaveType->id->toString(),
        'dateRange' => $startDate->format('Y-m-d'),
    ];

    $this->component->updated($this->user, $this->leaveRequestFacade);

    expect($this->component->isSubmitDisabled)->toBeFalse();
});

it('instantiateForm uses selected leaveType when already set', function (): void {
    $this->component->leaveType = $this->balanceLeaveType->id->toString();
    $this->leaveRequestFacade->expects('getLeaveTypeById')
        ->with($this->balanceLeaveType->id->toString())
        ->once()
        ->andReturn($this->balanceLeaveType);

    $method = new ReflectionMethod($this->component, 'instantiateForm');
    $form = $method->invoke($this->component);

    expect($form)->toBeInstanceOf(FormInterface::class);
});

it('instantiateForm defaults to first type when leaveType is null', function (): void {
    $this->component->leaveType = null;
    $types = [
        LeaveRequestTypeDTOFixture::create(['name' => 'Vacation']),
        LeaveRequestTypeDTOFixture::create(['name' => 'Sick']),
    ];
    $this->leaveRequestFacade->expects('getAllLeaveTypes')->once()->andReturn($types);

    $method = new ReflectionMethod($this->component, 'instantiateForm');
    $method->invoke($this->component);

    expect($this->component->leaveType)->toBe($types[0]->id->toString());
});

it('instantiateForm handles empty types list when leaveType is null', function (): void {
    $this->component->leaveType = null;
    $this->leaveRequestFacade->expects('getAllLeaveTypes')->once()->andReturn([]);

    $method = new ReflectionMethod($this->component, 'instantiateForm');
    $method->invoke($this->component);

    expect($this->component->leaveType)->toBeNull();
});

it('returns existing leave requests as serialized array', function (): void {
    $leaveRequest1 = App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture::create([
        'startDate' => new DateTimeImmutable('2026-04-01'),
        'endDate' => new DateTimeImmutable('2026-04-03'),
        'status' => App\Shared\Enum\LeaveRequestStatusEnum::Approved,
    ]);
    $leaveRequest2 = App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture::create([
        'startDate' => new DateTimeImmutable('2026-04-10'),
        'endDate' => new DateTimeImmutable('2026-04-10'),
        'status' => App\Shared\Enum\LeaveRequestStatusEnum::Pending,
    ]);

    $this->leaveRequestFacade->allows('getLeaveRequestsForUser')
        ->with($this->user->id->toString(), [
            App\Shared\Enum\LeaveRequestStatusEnum::Pending,
            App\Shared\Enum\LeaveRequestStatusEnum::Approved,
        ])
        ->andReturn([$leaveRequest1, $leaveRequest2]);

    $result = $this->component->getExistingLeaves();

    expect($result)->toHaveCount(2)
        ->and($result[0])->toMatchArray([
            'start' => '2026-04-01',
            'end' => '2026-04-03',
            'type' => $leaveRequest1->leaveType->name,
            'color' => $leaveRequest1->leaveType->borderColor,
            'status' => 'approved',
        ])
        ->and($result[1])->toMatchArray([
            'start' => '2026-04-10',
            'end' => '2026-04-10',
            'type' => $leaveRequest2->leaveType->name,
            'color' => $leaveRequest2->leaveType->borderColor,
            'status' => 'pending',
        ]);
});

it('returns empty array when user has no active leave requests', function (): void {
    $this->leaveRequestFacade->allows('getLeaveRequestsForUser')
        ->andReturn([]);

    $result = $this->component->getExistingLeaves();

    expect($result)->toBe([]);
});

it('returns empty public holidays array when user has no holiday calendar', function (): void {
    $this->holidayFacade->shouldNotReceive('getHolidayDaysForCountryBetweenDates');

    $result = $this->component->getPublicHolidays();

    expect($result)->toBe([]);
});

it('returns mapped public holidays for the user country and subdivision', function (): void {
    $this->user->holidayCalendar = new HolidayCalendar(
        id: Uuid::uuid4(),
        countryCode: 'DE',
        countryName: 'Germany',
    );
    $this->user->subdivisionCode = 'DE-BY';

    $holiday = new PublicHolidayDTO(
        id: Uuid::uuid4()->toString(),
        description: 'Christmas Day',
        countryCode: 'DE',
        date: new DateTimeImmutable('2026-12-25'),
    );

    $this->holidayFacade->allows('getHolidayDaysForCountryBetweenDates')
        ->with(
            Mockery::type(DateTimeImmutable::class),
            Mockery::type(DateTimeImmutable::class),
            'DE',
            'DE-BY',
        )
        ->andReturn([$holiday]);

    $result = $this->component->getPublicHolidays();

    expect($result)->toHaveCount(1)
        ->and($result[0])->toMatchArray([
            'date' => '2026-12-25',
            'description' => 'Christmas Day',
        ]);
});

it('asks for public holidays without a region when the user has none', function (): void {
    $this->user->holidayCalendar = new HolidayCalendar(
        id: Uuid::uuid4(),
        countryCode: 'DE',
        countryName: 'Germany',
    );
    $this->user->subdivisionCode = null;

    $globalHoliday = new PublicHolidayDTO(
        id: Uuid::uuid4()->toString(),
        description: 'German Unity Day',
        countryCode: 'DE',
        date: new DateTimeImmutable(sprintf('%s-10-03', date('Y'))),
    );

    $this->holidayFacade->allows('getHolidayDaysForCountryBetweenDates')
        ->with(
            Mockery::type(DateTimeImmutable::class),
            Mockery::type(DateTimeImmutable::class),
            'DE',
            null,
        )
        ->andReturn([$globalHoliday]);

    $result = $this->component->getPublicHolidays();

    expect($result)->toHaveCount(1)
        ->and($result[0])->toMatchArray([
            'date' => sprintf('%s-10-03', date('Y')),
            'description' => 'German Unity Day',
        ]);
});
