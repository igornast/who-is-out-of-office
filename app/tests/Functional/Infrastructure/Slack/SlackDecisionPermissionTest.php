<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\UserFacadeInterface;
use App\Tests\_fixtures\EnvOverride;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

const SLACK_DECISION_SIGNING_SECRET = 'slack-decision-signing-secret';

beforeEach(function (): void {
    $this->client = static::createClient();
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $users = $em->getRepository(User::class);
    $sickLeaveType = $em->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']);

    $owners = [
        'john' => 'user@whoisooo.app',
        'admin' => 'admin@whoisooo.app',
        'elena' => 'elena.novak@whoisooo.app',
    ];

    $requestIds = [];
    foreach ($owners as $owner => $email) {
        $leaveRequest = new LeaveRequest(
            id: Uuid::uuid4(),
            user: $users->findOneBy(['email' => $email]),
            status: LeaveRequestStatusEnum::Pending,
            leaveType: $sickLeaveType,
            startDate: new DateTimeImmutable('+30 days'),
            endDate: new DateTimeImmutable('+34 days'),
            workDays: 5,
        );
        $em->persist($leaveRequest);
        $requestIds[$owner] = $leaveRequest->id->toString();
    }
    $em->flush();

    $this->requestIds = $requestIds;
    $this->linkedUserIds = [];
});

afterEach(function (): void {
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $em->clear();

    foreach ($this->requestIds as $requestId) {
        $leaveRequest = $em->find(LeaveRequest::class, $requestId);
        if ($leaveRequest instanceof LeaveRequest) {
            $em->remove($leaveRequest);
        }
    }
    $em->flush();

    $userFacade = static::getContainer()->get(UserFacadeInterface::class);
    foreach ($this->linkedUserIds as $userId) {
        $userFacade->disconnectSlack($userId);
    }

    self::ensureKernelShutdown();
});

function linkSlackMember(string $email, string $slackMemberId): string
{
    $container = testContainer();
    $user = $container->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
    $userId = $user->id->toString();
    $container->get(UserFacadeInterface::class)->updateSlackMemberId($userId, $slackMemberId);

    return $userId;
}

function approveFromSlack(KernelBrowser $client, string $requestId, string $slackMemberId): int
{
    $parameters = [
        'payload' => json_encode([
            'actions' => [['value' => sprintf('leave-request_approved_%s', $requestId)]],
            'channel' => ['id' => 'C0000000000'],
            'user' => ['id' => $slackMemberId],
        ], JSON_THROW_ON_ERROR),
    ];
    $body = http_build_query($parameters);
    $timestamp = (string) time();
    $signature = sprintf('v0=%s', hash_hmac('sha256', sprintf('v0:%s:%s', $timestamp, $body), SLACK_DECISION_SIGNING_SECRET));

    EnvOverride::run('SLACK_SIGNING_SECRET', SLACK_DECISION_SIGNING_SECRET, fn () => $client->request(
        'POST',
        '/api/slack/interactive-endpoint',
        $parameters,
        server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_SIGNATURE' => $signature,
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
        ],
        content: $body,
    ));

    return $client->getResponse()->getStatusCode();
}

function slackDecisionRequest(string $requestId): LeaveRequest
{
    $em = testContainer()->get(EntityManagerInterface::class);
    $em->clear();

    return $em->find(LeaveRequest::class, $requestId);
}

it('keeps the request pending when the person may not decide', function (?string $clickerEmail, string $requestOwner): void {
    $slackMemberId = 'U-DECISION-CLICKER';
    if (null !== $clickerEmail) {
        $this->linkedUserIds[] = linkSlackMember($clickerEmail, $slackMemberId);
    }

    $statusCode = approveFromSlack($this->client, $this->requestIds[$requestOwner], $slackMemberId);
    $leaveRequest = slackDecisionRequest($this->requestIds[$requestOwner]);

    expect($statusCode)->toBe(200)
        ->and($leaveRequest->status)->toBe(LeaveRequestStatusEnum::Pending)
        ->and($leaveRequest->approvedBy)->toBeNull();
})->with([
    'no matching user' => [null, 'john'],
    'the employee on their own request' => ['user@whoisooo.app', 'john'],
    'manager of another team' => ['david.kim@whoisooo.app', 'john'],
    'admin on their own request' => ['admin@whoisooo.app', 'admin'],
    'manager on their own request' => ['elena.novak@whoisooo.app', 'elena'],
]);

it('saves the decision of the employee\'s manager', function (): void {
    $elenaId = linkSlackMember('elena.novak@whoisooo.app', 'U-DECISION-MANAGER');
    $this->linkedUserIds[] = $elenaId;

    $statusCode = approveFromSlack($this->client, $this->requestIds['john'], 'U-DECISION-MANAGER');
    $leaveRequest = slackDecisionRequest($this->requestIds['john']);

    expect($statusCode)->toBe(200)
        ->and($leaveRequest->status)->toBe(LeaveRequestStatusEnum::Approved)
        ->and($leaveRequest->approvedBy?->id->toString())->toBe($elenaId);
});

it('saves the decision of an admin', function (): void {
    $adminId = linkSlackMember('admin@whoisooo.app', 'U-DECISION-ADMIN');
    $this->linkedUserIds[] = $adminId;

    $statusCode = approveFromSlack($this->client, $this->requestIds['john'], 'U-DECISION-ADMIN');
    $leaveRequest = slackDecisionRequest($this->requestIds['john']);

    expect($statusCode)->toBe(200)
        ->and($leaveRequest->status)->toBe(LeaveRequestStatusEnum::Approved)
        ->and($leaveRequest->approvedBy?->id->toString())->toBe($adminId);
});
