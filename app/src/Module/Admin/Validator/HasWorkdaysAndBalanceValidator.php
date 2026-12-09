<?php

declare(strict_types=1);

namespace App\Module\Admin\Validator;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\NewLeaveRequestDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestSubmissionCheckDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Shared\Service\LeaveRequestSubmissionDateWindow;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

class HasWorkdaysAndBalanceValidator extends ConstraintValidator
{
    public function __construct(
        private readonly Security $security,
        private readonly LeaveRequestFacadeInterface $leaveRequestFacade,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param mixed|array{'start': \DateTimeImmutable, 'end': \DateTimeImmutable} $value
     */
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof HasWorkdaysAndBalance) {
            throw new UnexpectedTypeException($constraint, HasWorkdaysAndBalance::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!is_array($value) || !isset($value['start']) || !isset($value['end'])) {
            throw new UnexpectedValueException($value, 'datetime');
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        /** @var Form $form */
        $form = $this->context->getObject();

        /** @var NewLeaveRequestDTO $newLeaveRequestDTO */
        $newLeaveRequestDTO = $form->getParent()?->getData();
        $leaveType = $newLeaveRequestDTO->leaveType;
        if (!$leaveType instanceof LeaveRequestTypeDTO) {
            throw new UnexpectedTypeException($leaveType, LeaveRequestTypeDTO::class);
        }

        $check = $this->leaveRequestFacade->checkSubmission(new SubmitLeaveRequestCommand(
            userId: $user->id->toString(),
            leaveTypeId: $leaveType->id->toString(),
            startDate: $value['start'],
            endDate: $value['end'],
        ));

        if ($check->isAllowed()) {
            return;
        }

        $this->addViolation($constraint, $check);
    }

    private function addViolation(HasWorkdaysAndBalance $constraint, LeaveRequestSubmissionCheckDTO $check): void
    {
        $violation = $check->violation ?? LeaveRequestSubmissionViolationEnum::UnknownLeaveType;
        $message = match ($violation) {
            LeaveRequestSubmissionViolationEnum::MinNotice => $constraint->minNoticeDaysMessage,
            LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays => $constraint->maxConsecutiveDaysMessage,
            LeaveRequestSubmissionViolationEnum::NoWorkdays,
            LeaveRequestSubmissionViolationEnum::UnknownLeaveType => $constraint->noWorkdaysMessage,
            LeaveRequestSubmissionViolationEnum::InsufficientBalance => $constraint->notEnoughBalanceMessage,
            LeaveRequestSubmissionViolationEnum::InvalidDateRange => $constraint->invalidDateRangeMessage,
            LeaveRequestSubmissionViolationEnum::OutsideDateWindow => $constraint->outsideDateWindowMessage,
        };

        $builder = $this->context->buildViolation($message);
        if (in_array($violation, [LeaveRequestSubmissionViolationEnum::MinNotice, LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays], true)) {
            $builder->setParameter('{{ days }}', (string) $check->limit);
        }

        if (LeaveRequestSubmissionViolationEnum::OutsideDateWindow === $violation) {
            $bounds = LeaveRequestSubmissionDateWindow::bounds($this->clock);
            $builder
                ->setParameter('%from%', $bounds['from']->format('Y-m-d'))
                ->setParameter('%to%', $bounds['to']->format('Y-m-d'));
        }

        $builder->addViolation();
    }
}
