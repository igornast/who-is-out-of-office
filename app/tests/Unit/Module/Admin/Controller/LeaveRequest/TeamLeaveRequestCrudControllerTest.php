<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\Controller\LeaveRequest\TeamLeaveRequestCrudController;
use App\Module\Admin\Service\LeaveRequestDecisionService;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\BatchActionDto;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class TeamLeaveRequestTestableController extends TeamLeaveRequestCrudController
{
    public array $flashes = [];

    public bool $admin = true;

    public User $testUser;

    protected function getUser(): User
    {
        return $this->testUser;
    }

    protected function isAdmin(): bool
    {
        return $this->admin;
    }

    protected function isCsrfTokenValid(string $id, ?string $token): bool
    {
        return true;
    }

    protected function addFlash(string $type, mixed $message): void
    {
        $this->flashes[] = [$type, $message];
    }

    protected function redirectToIndex(): Response
    {
        return new RedirectResponse('/admin');
    }
}

beforeEach(function (): void {
    $this->leaveRequestFacade = mock(LeaveRequestFacadeInterface::class);
    $this->emailFacade = mock(EmailFacadeInterface::class);
    $this->translator = mock(TranslatorInterface::class);
    $this->approverId = Uuid::uuid4();
    $this->approver = new User(
        id: $this->approverId,
        firstName: 'Admin',
        lastName: 'User',
        email: 'admin@example.com',
        password: 'password',
        workingDays: [1, 2, 3, 4, 5],
    );
    $this->controller = new TeamLeaveRequestTestableController(
        mock(UrlGeneratorInterface::class),
        mock(CsrfTokenManagerInterface::class),
        $this->leaveRequestFacade,
        new LeaveRequestDecisionService($this->leaveRequestFacade, $this->emailFacade),
        $this->translator,
    );
    $this->controller->testUser = $this->approver;
});

function teamBatchContext(): AdminContext
{
    return new ReflectionClass(AdminContext::class)->newInstanceWithoutConstructor();
}

it('attributes a batch rejection to the current app user', function (): void {
    $leaveRequest = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
    ]);
    $this->leaveRequestFacade->expects('getById')->once()->with($leaveRequest->id->toString())->andReturn($leaveRequest);
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')
        ->once()
        ->withArgs(fn ($dto, $source, $actorUserId): bool => $leaveRequest === $dto
            && LeaveRequestStatusEnum::Rejected === $dto->status
            && BalanceLedgerSourceEnum::App === $source
            && $this->approverId->toString() === $actorUserId)
        ->andReturn(true);
    $this->emailFacade->expects('sendLeaveRequestRejectedEmail')->once()->with($leaveRequest);
    $this->translator->expects('trans')
        ->once()
        ->with('crud.team_leave_requests.batch.flash.rejected', ['%count%' => 1], 'admin')
        ->andReturn('translated:crud.team_leave_requests.batch.flash.rejected');

    $response = $this->controller->batchReject(
        teamBatchContext(),
        new BatchActionDto('batchReject', [$leaveRequest->id->toString()], LeaveRequest::class, 'token'),
    );

    expect($response->getTargetUrl())->toBe('/admin');
    expect($this->controller->flashes)->toBe([['success', 'translated:crud.team_leave_requests.batch.flash.rejected']]);
});

it('flashes the approved count after a batch approval', function (): void {
    $leaveRequest = LeaveRequestDTOFixture::create([
        'status' => LeaveRequestStatusEnum::Pending,
        'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
    ]);
    $this->leaveRequestFacade->expects('getById')->once()->with($leaveRequest->id->toString())->andReturn($leaveRequest);
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->once()->andReturn(true);
    $this->emailFacade->expects('sendLeaveRequestApprovedEmail')->once()->with($leaveRequest);
    $this->translator->expects('trans')
        ->once()
        ->with('crud.team_leave_requests.batch.flash.approved', ['%count%' => 1], 'admin')
        ->andReturn('translated:crud.team_leave_requests.batch.flash.approved');

    $response = $this->controller->batchApprove(
        teamBatchContext(),
        new BatchActionDto('batchApprove', [$leaveRequest->id->toString()], LeaveRequest::class, 'token'),
    );

    expect($response->getTargetUrl())->toBe('/admin')
        ->and($this->controller->flashes)->toBe([['success', 'translated:crud.team_leave_requests.batch.flash.approved']]);
});

it('emails only the employees whose request the batch changed', function (string $action, LeaveRequestStatusEnum $status, string $emailMethod, string $otherEmailMethod): void {
    $requests = [
        LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString(), 'managerId' => $this->approverId->toString()]),
        ]),
        LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString(), 'managerId' => $this->approverId->toString()]),
        ]),
        LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString(), 'managerId' => $this->approverId->toString()]),
        ]),
    ];
    foreach ($requests as $request) {
        $this->leaveRequestFacade->expects('getById')->once()->with($request->id->toString())->andReturn($request);
    }
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')
        ->times(3)
        ->withArgs(fn ($dto): bool => $dto->status === $status)
        ->andReturn(false, true, true);
    $emailed = [];
    $this->emailFacade->expects($emailMethod)->twice()->withArgs(function ($dto) use (&$emailed): bool {
        $emailed[] = $dto;

        return true;
    });
    $this->emailFacade->expects($otherEmailMethod)->never();
    $flashKey = sprintf('crud.team_leave_requests.batch.flash.%s', $status->value);
    $translatedFlash = sprintf('translated:%s', $flashKey);
    $this->translator->expects('trans')
        ->once()
        ->with($flashKey, ['%count%' => 2], 'admin')
        ->andReturn($translatedFlash);

    $response = $this->controller->{$action}(
        teamBatchContext(),
        new BatchActionDto($action, array_map(static fn ($request): string => $request->id->toString(), $requests), LeaveRequest::class, 'token'),
    );

    expect($response->getTargetUrl())->toBe('/admin')
        ->and($emailed)->toBe([$requests[1], $requests[2]])
        ->and($this->controller->flashes)->toBe([['success', $translatedFlash]]);
})->with([
    'approve' => ['batchApprove', LeaveRequestStatusEnum::Approved, 'sendLeaveRequestApprovedEmail', 'sendLeaveRequestRejectedEmail'],
    'reject' => ['batchReject', LeaveRequestStatusEnum::Rejected, 'sendLeaveRequestRejectedEmail', 'sendLeaveRequestApprovedEmail'],
]);

it('skips a request the approver cannot decide without sending an email', function (string $case): void {
    $this->controller->admin = false;
    $leaveRequest = match ($case) {
        'missing' => null,
        'already approved' => LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Approved,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString(), 'managerId' => $this->approverId->toString()]),
        ]),
        'own request' => LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $this->approverId->toString(), 'managerId' => $this->approverId->toString()]),
        ]),
        'another manager report' => LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString(), 'managerId' => Uuid::uuid4()->toString()]),
        ]),
    };
    $id = $leaveRequest?->id->toString() ?? Uuid::uuid4()->toString();
    $this->leaveRequestFacade->expects('getById')->once()->with($id)->andReturn($leaveRequest);
    $this->leaveRequestFacade->expects('updateAndRestoreBalanceIfNeeded')->never();
    $this->emailFacade->expects('sendLeaveRequestApprovedEmail')->never();
    $this->emailFacade->expects('sendLeaveRequestRejectedEmail')->never();
    $this->translator->expects('trans')
        ->once()
        ->with('crud.team_leave_requests.batch.flash.approved', ['%count%' => 0], 'admin')
        ->andReturn('translated:crud.team_leave_requests.batch.flash.approved');

    $response = $this->controller->batchApprove(
        teamBatchContext(),
        new BatchActionDto('batchApprove', [$id], LeaveRequest::class, 'token'),
    );

    expect($response->getTargetUrl())->toBe('/admin')
        ->and($this->controller->flashes)->toBe([['success', 'translated:crud.team_leave_requests.batch.flash.approved']]);
})->with([
    'missing',
    'already approved',
    'own request',
    'another manager report',
]);
