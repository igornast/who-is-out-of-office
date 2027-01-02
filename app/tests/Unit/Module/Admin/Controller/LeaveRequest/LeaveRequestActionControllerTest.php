<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\NewLeaveRequestDTO;
use App\Module\Admin\Controller\LeaveRequest\LeaveRequestActionController;
use App\Module\Admin\Service\LeaveRequestDecisionService;
use App\Shared\Enum\LeaveRequestPermission;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Exception\LeaveRequestSubmissionRejectedException;
use App\Shared\Exception\LeaveRequestWithdrawalRejectedException;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Handler\LeaveRequest\Command\SubmitLeaveRequestCommand;
use App\Shared\Handler\LeaveRequest\Command\WithdrawLeaveRequestCommand;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestTypeDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class NewLeaveRequestTestableController extends LeaveRequestActionController
{
    public array $flashes = [];

    public FormInterface $form;

    public ?LeaveRequestTypeDTO $leaveType = null;

    public ?DateTimeImmutable $startDate = null;

    public ?DateTimeImmutable $endDate = null;

    protected function createForm(string $type, mixed $data = null, array $options = []): FormInterface
    {
        if ($data instanceof NewLeaveRequestDTO) {
            $data->leaveType = $this->leaveType;
            $data->startDate = $this->startDate;
            $data->endDate = $this->endDate;
        }

        return $this->form;
    }

    protected function addFlash(string $type, mixed $message): void
    {
        $this->flashes[$type] = $message;
    }
}

beforeEach(function (): void {
    $this->leaveRequestFacade = mock(LeaveRequestFacadeInterface::class);
    $this->urlGenerator = mock(UrlGeneratorInterface::class);
    $this->translator = mock(TranslatorInterface::class);
    $this->translatedCalls = [];
    $testCase = $this;
    $this->translator->allows('trans')->andReturnUsing(function (string $id, array $parameters = [], ?string $domain = null) use ($testCase): string {
        $testCase->translatedCalls[] = [$id, $parameters, $domain];

        return 'translated:'.$id;
    });

    $this->currentUserId = Uuid::uuid4();
    $this->currentUser = new User(
        id: $this->currentUserId,
        firstName: 'Current',
        lastName: 'User',
        email: 'current@whoisooo.app',
        password: 'password',
        workingDays: [1, 2, 3, 4, 5],
    );

    $this->authChecker = mock(AuthorizationCheckerInterface::class);
    $this->csrfManager = mock(CsrfTokenManagerInterface::class);
    $this->csrfManager->allows('isTokenValid')->andReturn(true);

    $token = mock(TokenInterface::class);
    $token->allows('getUser')->andReturn($this->currentUser);

    $tokenStorage = mock(TokenStorageInterface::class);
    $tokenStorage->allows('getToken')->andReturn($token);

    $container = mock(ContainerInterface::class);
    $container->allows('has')->with('serializer')->andReturn(false);
    $container->allows('has')->andReturn(true);
    $container->allows('get')->with('security.authorization_checker')->andReturn($this->authChecker);
    $container->allows('get')->with('security.csrf.token_manager')->andReturn($this->csrfManager);
    $container->allows('get')->with('security.token_storage')->andReturn($tokenStorage);

    $this->emailFacade = mock(EmailFacadeInterface::class);

    $this->controller = new NewLeaveRequestTestableController(
        $this->urlGenerator,
        $this->leaveRequestFacade,
        $this->translator,
        new LeaveRequestDecisionService($this->leaveRequestFacade, $this->emailFacade),
        new MockClock(new DateTimeImmutable('2026-06-15 10:00:00')),
    );
    $this->controller->setContainer($container);
});

function jsonRequest(string $method = 'POST'): Request
{
    $request = Request::create('/', $method);
    $request->headers->set('Accept', 'application/json');
    $request->request->set('_token', 'valid-token');

    return $request;
}

describe('withdraw', function (): void {
    it('returns 404 when leave request not found', function (): void {
        $this->leaveRequestFacade->expects('getById')->with('non-existent-id')->andReturn(null);

        $this->controller->withdraw(jsonRequest(), 'non-existent-id');
    })->throws(NotFoundHttpException::class);

    it('denies access when current user is not the owner', function (): void {
        $otherUserId = Uuid::uuid4()->toString();
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $otherUserId]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Withdraw->value === $attr && $subject === $leaveRequest)->andReturn(false);

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN)
            ->and(json_decode($response->getContent(), true))
            ->toMatchArray([
                'success' => false,
                'message' => 'translated:leave_request.action.error.access_denied',
            ]);
    });

    it('allows owner to withdraw their pending request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Withdraw->value === $attr && $subject === $leaveRequest)->andReturn(true);
        $withdrawn = clone $leaveRequest;
        $withdrawn->status = LeaveRequestStatusEnum::Withdrawn;
        $this->leaveRequestFacade->expects('withdraw')->once()->withArgs(
            fn (WithdrawLeaveRequestCommand $command): bool => $command->leaveRequestId === $leaveRequest->id->toString()
                && $command->actorUserId === $this->currentUserId->toString()
                && BalanceLedgerSourceEnum::App === $command->source,
        )->andReturn($withdrawn);

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_OK)
            ->and(json_decode($response->getContent(), true))
            ->toMatchArray([
                'status' => 'withdrawn',
                'statusLabel' => 'translated:leave_request.status.withdrawn',
            ]);
    });

    it('allows owner to withdraw their approved request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Approved,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Withdraw->value === $attr && $subject === $leaveRequest)->andReturn(true);
        $this->leaveRequestFacade->expects('withdraw')->once()->withArgs(
            fn (WithdrawLeaveRequestCommand $command): bool => $command->leaveRequestId === $leaveRequest->id->toString()
                && $command->actorUserId === $this->currentUserId->toString()
                && BalanceLedgerSourceEnum::App === $command->source,
        )->andReturnUsing(function () use ($leaveRequest): LeaveRequestDTO {
            $withdrawn = clone $leaveRequest;
            $withdrawn->status = LeaveRequestStatusEnum::Withdrawn;

            return $withdrawn;
        });

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_OK)
            ->and(json_decode($response->getContent(), true)['status'])->toBe('withdrawn');
    });

    it('rejects withdrawal of already rejected request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Rejected,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Withdraw->value === $attr && $subject === $leaveRequest)->andReturn(true);
        $this->leaveRequestFacade->expects('withdraw')->once()->andThrow(
            new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotWithdrawable),
        );

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->and(json_decode($response->getContent(), true)['message'])
            ->toBe('translated:leave_request.action.error.only_pending_or_approved_withdraw');
    });

    it('returns 422 with the translated message when status changed during withdrawal', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->andReturn(true);
        $this->leaveRequestFacade->expects('withdraw')->once()->andThrow(
            new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::StatusChanged),
        );

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->and(json_decode($response->getContent(), true)['message'])
            ->toBe('translated:leave_request.action.error.status_changed');
    });

    it('returns 422 with the translated message when approved leave has started', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Approved,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->andReturn(true);
        $this->leaveRequestFacade->expects('withdraw')->once()->andThrow(
            new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::AlreadyStarted),
        );

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->and(json_decode($response->getContent(), true)['message'])
            ->toBe('translated:leave_request.action.error.already_started');
    });

    it('returns 403 when the facade rejects withdrawal because the actor is not the owner', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->andReturn(true);
        $this->leaveRequestFacade->expects('withdraw')->once()->andThrow(
            new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotOwner),
        );

        $response = $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN)
            ->and(json_decode($response->getContent(), true))
            ->toMatchArray([
                'success' => false,
                'message' => 'translated:leave_request.action.error.access_denied',
            ]);
    });

    it('returns a 404 exception when the facade reports a missing request during withdrawal', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->andReturn(true);
        $this->leaveRequestFacade->expects('withdraw')->once()->andThrow(
            new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotFound),
        );

        try {
            $this->controller->withdraw(jsonRequest(), $leaveRequest->id->toString());
        } catch (NotFoundHttpException $exception) {
            expect($exception->getStatusCode())->toBe(Response::HTTP_NOT_FOUND);

            return;
        }

        test()->fail('Expected NotFoundHttpException.');
    });
});

describe('approve', function (): void {
    it('denies access for regular users', function (): void {
        $otherUserId = Uuid::uuid4()->toString();
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $otherUserId]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(false);

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
    });

    it('denies self-approval', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(false);

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
    });

    it('denies manager approving non-direct-report request', function (): void {
        $otherManagerId = Uuid::uuid4()->toString();
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => $otherManagerId,
            ]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(false);

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
    });

    it('allows manager to approve direct report request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => $this->currentUserId->toString(),
            ]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(true);
        $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')
            ->withArgs(fn (LeaveRequestDTO $dto, BalanceLedgerSourceEnum $source, ?string $actorUserId) => LeaveRequestStatusEnum::Approved === $dto->status
                && null !== $dto->approvedBy
                && BalanceLedgerSourceEnum::App === $source
                && $this->currentUserId->toString() === $actorUserId)
            ->once()
            ->andReturn(true);
        $this->emailFacade->expects('sendLeaveRequestApprovedEmail')->once();

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_OK)
            ->and(json_decode($response->getContent(), true))
            ->toMatchArray([
                'status' => 'approved',
                'statusLabel' => 'translated:leave_request.status.approved',
            ]);
    });

    it('allows admin to approve any request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(true);
        $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->once()->andReturn(true);
        $this->emailFacade->expects('sendLeaveRequestApprovedEmail')->once();

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_OK);
    });

    it('does not email when another transition won the race', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => $this->currentUserId->toString(),
            ]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->andReturn(true);
        $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->once()->andReturn(false);
        $this->emailFacade->expects('sendLeaveRequestApprovedEmail')->never();

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->and(json_decode($response->getContent(), true)['message'])
            ->toBe('translated:leave_request.action.error.status_changed');
    });

    it('rejects approving non-pending request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Approved,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(true);

        $response = $this->controller->approve(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY);
    });
});

describe('reject', function (): void {
    it('denies access for regular users', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(false);

        $response = $this->controller->reject(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
    });

    it('allows manager to reject direct report request', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => $this->currentUserId->toString(),
            ]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(true);
        $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')
            ->withArgs(fn (LeaveRequestDTO $dto, BalanceLedgerSourceEnum $source, ?string $actorUserId) => LeaveRequestStatusEnum::Rejected === $dto->status
                && null !== $dto->approvedBy
                && BalanceLedgerSourceEnum::App === $source
                && $this->currentUserId->toString() === $actorUserId)
            ->once()
            ->andReturn(true);
        $this->emailFacade->expects('sendLeaveRequestRejectedEmail')->once();

        $response = $this->controller->reject(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_OK)
            ->and(json_decode($response->getContent(), true))
            ->toMatchArray([
                'status' => 'rejected',
                'statusLabel' => 'translated:leave_request.status.rejected',
            ]);
    });

    it('denies self-rejection', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->currentUserId->toString()]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->withArgs(fn (string $attr, mixed $subject) => LeaveRequestPermission::Manage->value === $attr && $subject === $leaveRequest)->andReturn(false);

        $response = $this->controller->reject(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
    });

    it('does not email when another transition won the race', function (): void {
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => $this->currentUserId->toString(),
            ]),
        ]);

        $this->leaveRequestFacade->expects('getById')->andReturn($leaveRequest);
        $this->authChecker->expects('isGranted')->andReturn(true);
        $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->once()->andReturn(false);
        $this->emailFacade->expects('sendLeaveRequestRejectedEmail')->never();

        $response = $this->controller->reject(jsonRequest(), $leaveRequest->id->toString());

        expect($response->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->and(json_decode($response->getContent(), true)['message'])
            ->toBe('translated:leave_request.action.error.status_changed');
    });
});

describe('new', function (): void {
    it('flashes the translated limit violation and redirects to the new request form', function (): void {
        $form = mock(FormInterface::class);
        $form->allows('handleRequest');
        $form->allows('isSubmitted')->andReturnTrue();
        $form->allows('isValid')->andReturnTrue();
        $this->controller->form = $form;
        $this->controller->leaveType = LeaveRequestTypeDTOFixture::create();
        $this->controller->startDate = new DateTimeImmutable('2026-06-16');
        $this->controller->endDate = new DateTimeImmutable('2026-06-18');

        $this->leaveRequestFacade->expects('submit')->once()->withArgs(
            fn (SubmitLeaveRequestCommand $command): bool => $command->userId === $this->currentUserId->toString()
                && $command->leaveTypeId === $this->controller->leaveType?->id->toString()
                && $command->startDate == $this->controller->startDate
                && $command->endDate == $this->controller->endDate
                && BalanceLedgerSourceEnum::App === $command->source,
        )->andThrow(
            new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::MinNotice, 3),
        );
        $this->urlGenerator->expects('generate')->with('app_dashboard_requests_new')->once()->andReturn('/app/dashboard/requests/new');

        $response = $this->controller->new(new Request());

        expect($response->getTargetUrl())->toBe('/app/dashboard/requests/new')
            ->and($this->controller->flashes)->toBe(['danger' => 'translated:leave_request.validation.min_notice'])
            ->and($this->translatedCalls)->toBe([['leave_request.validation.min_notice', ['%days%' => 3], 'validators']]);
    });

    it('flashes the translated date-window violation without a days parameter and redirects', function (): void {
        $form = mock(FormInterface::class);
        $form->allows('handleRequest');
        $form->allows('isSubmitted')->andReturnTrue();
        $form->allows('isValid')->andReturnTrue();
        $this->controller->form = $form;
        $this->controller->leaveType = LeaveRequestTypeDTOFixture::create();
        $this->controller->startDate = new DateTimeImmutable('2026-06-16');
        $this->controller->endDate = new DateTimeImmutable('2026-06-18');

        $this->leaveRequestFacade->expects('submit')->once()->withArgs(
            fn (SubmitLeaveRequestCommand $command): bool => $command->userId === $this->currentUserId->toString()
                && $command->leaveTypeId === $this->controller->leaveType?->id->toString()
                && $command->startDate == $this->controller->startDate
                && $command->endDate == $this->controller->endDate
                && BalanceLedgerSourceEnum::App === $command->source,
        )->andThrow(
            new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::OutsideDateWindow),
        );
        $this->urlGenerator->expects('generate')->with('app_dashboard_requests_new')->once()->andReturn('/app/dashboard/requests/new');

        $response = $this->controller->new(new Request());

        expect($response->getTargetUrl())->toBe('/app/dashboard/requests/new')
            ->and($this->controller->flashes)->toBe(['danger' => 'translated:leave_request.validation.outside_date_window'])
            ->and($this->translatedCalls)->toBe([[
                'leave_request.validation.outside_date_window',
                ['%from%' => '2025-01-01', '%to%' => '2027-12-31'],
                'validators',
            ]]);
    });

    it('flashes the translated success message and redirects to the leave request list', function (): void {
        $form = mock(FormInterface::class);
        $form->allows('handleRequest');
        $form->allows('isSubmitted')->andReturnTrue();
        $form->allows('isValid')->andReturnTrue();
        $this->controller->form = $form;
        $this->controller->leaveType = LeaveRequestTypeDTOFixture::create();
        $this->controller->startDate = new DateTimeImmutable('2026-06-16');
        $this->controller->endDate = new DateTimeImmutable('2026-06-18');

        $this->leaveRequestFacade->expects('submit')->once()->withArgs(
            fn (SubmitLeaveRequestCommand $command): bool => $command->userId === $this->currentUserId->toString()
                && $command->leaveTypeId === $this->controller->leaveType?->id->toString()
                && $command->startDate == $this->controller->startDate
                && $command->endDate == $this->controller->endDate
                && BalanceLedgerSourceEnum::App === $command->source,
        );
        $this->urlGenerator->expects('generate')->with('app_dashboard_app_leave_request_index')->once()->andReturn('/app/leave-requests');

        $response = $this->controller->new(new Request());

        expect($response->getTargetUrl())->toBe('/app/leave-requests')
            ->and($this->controller->flashes)->toBe(['success' => 'translated:leave_request.new.flash.created'])
            ->and($this->translatedCalls)->toBe([['leave_request.new.flash.created', [], 'admin']]);
    });
});
