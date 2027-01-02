<?php

declare(strict_types=1);

namespace App\Module\Admin\Twig\Components;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\NewLeaveRequestDTO;
use App\Module\Admin\Form\NewLeaveRequestFormType;
use App\Shared\DTO\Holiday\PublicHolidayDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Exception\MalformedIdException;
use App\Shared\Facade\HolidayFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('LeaveRequestForm', template: '@AppAdmin/component/LeaveRequestForm.html.twig')]
class LeaveRequestForm extends AbstractController
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;

    public string $infoBox = '';

    public bool $isSubmitDisabled = true;

    #[LiveProp(writable: true)]
    public ?string $leaveType = null;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly HolidayFacadeInterface $holidayFacade,
    ) {
    }

    #[PostHydrate]
    public function rejectMalformedLeaveType(): void
    {
        if (null !== $this->leaveType && '' !== $this->leaveType && !Uuid::isValid($this->leaveType)) {
            throw new MalformedIdException();
        }
    }

    /**
     * @return array<int, array{start: string, end: string, type: string, color: string, status: string}>
     */
    public function getExistingLeaves(): array
    {
        /** @var User $user */
        $user = $this->getUser();

        $leaveRequests = $this->leaveRequestFacade->getLeaveRequestsForUser(
            $user->id->toString(),
            [LeaveRequestStatusEnum::Pending, LeaveRequestStatusEnum::Approved],
        );

        return array_map(
            fn (LeaveRequestDTO $lr) => [
                'start' => $lr->startDate->format('Y-m-d'),
                'end' => $lr->endDate->format('Y-m-d'),
                'type' => $lr->leaveType->name,
                'color' => $lr->leaveType->borderColor,
                'status' => $lr->status->value,
            ],
            $leaveRequests,
        );
    }

    /**
     * @return array<int, array{date: string, description: string}>
     */
    public function getPublicHolidays(): array
    {
        /** @var User $user */
        $user = $this->getUser();

        $countryCode = $user->holidayCalendar?->countryCode;
        if (null === $countryCode) {
            return [];
        }

        $currentYear = (int) new \DateTimeImmutable()->format('Y');
        $startDate = new \DateTimeImmutable(sprintf('%d-01-01', $currentYear - 1));
        $endDate = new \DateTimeImmutable(sprintf('%d-12-31', $currentYear + 1));

        $holidays = $this->holidayFacade->getHolidayDaysForCountryBetweenDates(
            $startDate,
            $endDate,
            $countryCode,
            $user->subdivisionCode,
        );

        return array_map(
            fn (PublicHolidayDTO $holiday) => [
                'date' => $holiday->date->format('Y-m-d'),
                'description' => $holiday->description,
            ],
            $holidays,
        );
    }

    protected function instantiateForm(): FormInterface
    {
        $dto = new NewLeaveRequestDTO();
        if (null !== $this->leaveType) {
            $dto->leaveType = $this->leaveRequestFacade->getLeaveTypeById($this->leaveType);

            return $this->createForm(NewLeaveRequestFormType::class, $dto);
        }

        $allTypes = $this->leaveRequestFacade->getAllLeaveTypes();
        if (!empty($allTypes)) {
            $dto->leaveType = array_first($allTypes);
            $this->leaveType = array_first($allTypes)->id->toString();
        }

        return $this->createForm(NewLeaveRequestFormType::class, $dto);
    }

    #[LiveAction]
    public function updated(
        #[CurrentUser]
        User $user,
        LeaveRequestFacadeInterface $leaveRequestFacade,
    ): void {
        $this->isSubmitDisabled = true;
        $this->infoBox = '';

        $rangeString = $this->formValues['dateRange'] ?? null;
        if (empty($rangeString)) {
            return;
        }

        [$start, $end] = $this->extractStartAndEnd($rangeString);
        if (empty($start) || null === $this->leaveType) {
            return;
        }

        if (empty($end)) {
            $end = $start;
        }

        $startDate = \DateTimeImmutable::createFromFormat('Y-m-d', $start);
        $endDate = \DateTimeImmutable::createFromFormat('Y-m-d', $end);

        if (!$startDate || !$endDate) {
            throw new \InvalidArgumentException('Start date and end date are not valid');
        }

        $check = $leaveRequestFacade->checkSubmission(new SubmitLeaveRequestCommand(
            userId: $user->id->toString(),
            leaveTypeId: $this->leaveType,
            startDate: $startDate,
            endDate: $endDate,
        ));

        $violation = $check->violation;
        if (LeaveRequestSubmissionViolationEnum::InvalidDateRange === $violation
            || LeaveRequestSubmissionViolationEnum::OutsideDateWindow === $violation
        ) {
            return;
        }

        if (false === $check->affectsBalance || LeaveRequestSubmissionViolationEnum::UnknownLeaveType === $violation) {
            $this->isSubmitDisabled = false;

            return;
        }

        if (null === $violation) {
            $this->infoBox = $this->generateInfoBox($check->workDays, $check->currentBalance - $check->workDays);
            $this->isSubmitDisabled = false;

            return;
        }

        match ($violation) {
            LeaveRequestSubmissionViolationEnum::MinNotice => $this->infoBox = $this->generateMinNoticeBox($check->limit ?? 0),
            LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays => $this->infoBox = $this->generateMaxConsecutiveDaysBox($check->limit ?? 0),
            LeaveRequestSubmissionViolationEnum::InsufficientBalance => $this->infoBox = $this->generateNoBalanceBox($check->currentBalance),
            LeaveRequestSubmissionViolationEnum::NoWorkdays => $this->infoBox = $this->generateInfoBox(0, $check->currentBalance),
        };

        if (LeaveRequestSubmissionViolationEnum::NoWorkdays === $violation) {
            $this->isSubmitDisabled = false;
        }
    }

    /**
     * @return string[]
     */
    public function extractStartAndEnd(string $rageString): array
    {
        return explode(' to ', $rageString.' to ');
    }

    private function generateInfoBox(int $workdaysNumber, int $remainingBalance): string
    {
        $message = $this->translator->trans(
            'leave_request.new.info_box',
            ['%workdays%' => $workdaysNumber, '%remaining%' => $remainingBalance],
            'admin',
        );

        return sprintf('<div class="alert alert-info mt-3" id="infoBox">%s</div>', $message);
    }

    private function generateMinNoticeBox(int $minNoticeDays): string
    {
        $message = $this->translator->trans(
            'leave_request.new.min_notice_box',
            ['%days%' => $minNoticeDays],
            'admin',
        );

        return sprintf('<div class="alert alert-warning mt-3" id="minNoticeBox">%s</div>', $message);
    }

    private function generateMaxConsecutiveDaysBox(int $maxConsecutiveDays): string
    {
        $message = $this->translator->trans(
            'leave_request.new.max_consecutive_box',
            ['%days%' => $maxConsecutiveDays],
            'admin',
        );

        return sprintf('<div class="alert alert-warning mt-3" id="maxConsecutiveBox">%s</div>', $message);
    }

    private function generateNoBalanceBox(int $remainingBalance): string
    {
        $message = $this->translator->trans(
            'leave_request.new.no_balance_box',
            ['%remaining%' => $remainingBalance],
            'admin',
        );

        return sprintf('<div class="alert alert-warning mt-3" id="noBalanceBox">%s</div>', $message);
    }
}
