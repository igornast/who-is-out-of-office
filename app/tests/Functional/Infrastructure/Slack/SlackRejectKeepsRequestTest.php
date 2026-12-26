<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\BalanceLedgerEntry;
use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\UseCase\Command\UpdateLeaveRequestWithInteractiveNotificationCommandHandler;
use App\Shared\Enum\BalanceLedgerEntryTypeEnum;
use App\Shared\Enum\BalanceLedgerSourceEnum;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Handler\User\Command\RecordBalanceChangeCommand;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    self::bootKernel();
    $this->em = self::getContainer()->get(EntityManagerInterface::class);
    $this->handler = self::getContainer()->get(UpdateLeaveRequestWithInteractiveNotificationCommandHandler::class);
    $connection = $this->em->getConnection();
    $this->originalBalance = (int) $connection->fetchOne('SELECT current_leave_balance FROM user WHERE email = ?', ['user@whoisooo.app']);
    $connection->executeStatement('UPDATE user SET current_leave_balance = ? WHERE email = ?', [24, 'user@whoisooo.app']);
    $users = $this->em->getRepository(User::class);
    $vacationType = $this->em->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Vacation']);

    $this->leaveRequest = new LeaveRequest(
        id: Uuid::uuid4(),
        user: $users->findOneBy(['email' => 'user@whoisooo.app']),
        status: LeaveRequestStatusEnum::Pending,
        leaveType: $vacationType,
        startDate: new DateTimeImmutable('+30 days'),
        endDate: new DateTimeImmutable('+34 days'),
        workDays: 5,
    );
    $this->em->persist($this->leaveRequest);
    $this->em->flush();

    $this->reviewer = $users->findOneBy(['email' => 'elena.novak@whoisooo.app']);
    self::getContainer()->get(UserFacadeInterface::class)->updateSlackMemberId($this->reviewer->id->toString(), 'U-BALANCE-REVIEWER');
});

afterEach(function (): void {
    $this->em->getConnection()->executeStatement('UPDATE user SET current_leave_balance = ? WHERE email = ?', [$this->originalBalance, 'user@whoisooo.app']);
    $this->em->clear();

    $entries = $this->em->getRepository(BalanceLedgerEntry::class)->findBy(['leaveRequest' => $this->leaveRequest->id->toString()]);
    foreach ($entries as $entry) {
        $this->em->remove($entry);
    }
    $this->em->remove($this->em->find(LeaveRequest::class, $this->leaveRequest->id));
    $this->em->flush();

    self::getContainer()->get(UserFacadeInterface::class)->disconnectSlack($this->reviewer->id->toString());

    self::ensureKernelShutdown();
});

it('keeps the rejected request and writes a Slack-sourced restoration entry', function () {
    $leaveRequest = $this->leaveRequest;

    expect($leaveRequest)->toBeInstanceOf(LeaveRequest::class);

    $requestId = $leaveRequest->id->toString();
    $userId = $leaveRequest->user->id->toString();
    $balanceBefore = $leaveRequest->user->currentLeaveBalance;
    $workDays = $leaveRequest->workDays;
    $userFacade = self::getContainer()->get(UserFacadeInterface::class);
    $userFacade->openInitialLeavePeriod($userId);
    $userFacade->recordBalanceChange(new RecordBalanceChangeCommand(
        userId: $userId,
        delta: -$workDays,
        type: BalanceLedgerEntryTypeEnum::Usage,
        source: BalanceLedgerSourceEnum::App,
        leaveRequestId: $requestId,
    ));
    $actor = $this->reviewer;

    $notification = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Rejected,
        type: 'leaveRequest',
        identifier: $requestId,
        channel: 'C0000000000',
        responseUrl: null,
        memberId: 'U-BALANCE-REVIEWER',
    );

    $firstResult = $this->handler->handle($notification);
    $retryResult = $this->handler->handle($notification);

    $this->em->clear();

    $reloaded = $this->em->getRepository(LeaveRequest::class)->find($requestId);
    $user = $this->em->getRepository(User::class)->find($userId);
    $entries = $this->em->getRepository(BalanceLedgerEntry::class)->findBy([
        'leaveRequest' => $requestId,
        'type' => BalanceLedgerEntryTypeEnum::Restoration,
    ]);

    expect($firstResult)->not->toBeNull()
        ->and($retryResult)->toBeNull()
        ->and($reloaded)->not->toBeNull()
        ->and($reloaded->status)->toBe(LeaveRequestStatusEnum::Rejected)
        ->and($reloaded->approvedBy?->id->toString())->toBe($actor->id->toString())
        ->and($user)->not->toBeNull()
        ->and($user->currentLeaveBalance)->toBe($balanceBefore)
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]->source)->toBe(BalanceLedgerSourceEnum::Slack)
        ->and($entries[0]->actor?->id->toString())->toBe($actor->id->toString())
        ->and($entries[0]->delta)->toBe($workDays)
        ->and($entries[0]->balanceAfter)->toBe($balanceBefore);
});
