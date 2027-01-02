<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Tests\_fixtures\EnvOverride;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

const MALFORMED_BODY_ID_MESSAGE = 'The ID in this request has the wrong format.';
const MALFORMED_BODY_SLACK_SECRET = 'malformed-body-signing-secret';

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->client->disableReboot();
    $this->em = static::getContainer()->get(EntityManagerInterface::class);
    $users = $this->em->getRepository(User::class);
    $this->manager = $users->findOneBy(['email' => 'elena.novak@whoisooo.app']);
    $this->regularUser = $users->findOneBy(['email' => 'user@whoisooo.app']);

    $leaveRequest = new LeaveRequest(
        id: Uuid::uuid4(),
        user: $this->regularUser,
        status: LeaveRequestStatusEnum::Pending,
        leaveType: $this->em->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']),
        startDate: new DateTimeImmutable('+30 days'),
        endDate: new DateTimeImmutable('+34 days'),
        workDays: 5,
    );
    $this->em->persist($leaveRequest);
    $this->em->flush();

    $this->pendingRequestId = $leaveRequest->id->toString();
});

afterEach(function (): void {
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $em->clear();
    $em->remove($em->find(LeaveRequest::class, $this->pendingRequestId));
    $em->flush();

    self::ensureKernelShutdown();
});

function malformedBodyBatchPost(KernelBrowser $client, string $action, array $entityIds, ?string $csrfToken = null): Crawler
{
    $button = $client->request('GET', '/app/dashboard/team/leave-requests')
        ->filter(sprintf('[data-action-batch="true"][data-action-url*="%s"]', $action));

    return $client->request('POST', $button->attr('data-action-url'), [
        'batchActionName' => lcfirst(str_replace('-', '', ucwords($action, '-'))),
        'batchActionEntityIds' => $entityIds,
        'entityFqcn' => $button->attr('data-entity-fqcn'),
        'batchActionCsrfToken' => $csrfToken ?? $button->attr('data-action-csrf-token'),
    ]);
}

function malformedBodyLivePost(KernelBrowser $client, string $url, array $updated): int
{
    $props = $client->request('GET', '/app/dashboard/leave-requests/new')
        ->filter('[data-live-name-value="LeaveRequestForm"]')
        ->attr('data-live-props-value');

    $client->request(
        'POST',
        $url,
        ['data' => json_encode(['props' => json_decode($props, true), 'updated' => $updated], JSON_THROW_ON_ERROR)],
        server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html'],
    );

    return $client->getResponse()->getStatusCode();
}

function malformedBodyDateRange(): string
{
    return sprintf(
        '%s to %s',
        new DateTimeImmutable('+30 days')->format('Y-m-d'),
        new DateTimeImmutable('+34 days')->format('Y-m-d'),
    );
}

function malformedBodySlackPost(KernelBrowser $client, string $value, string $slackEnabled): int
{
    $parameters = [
        'payload' => json_encode([
            'actions' => [['value' => $value]],
            'channel' => ['id' => 'C0000000000'],
            'user' => ['id' => 'U-MALFORMED-BODY'],
        ], JSON_THROW_ON_ERROR),
    ];
    $body = http_build_query($parameters);
    $timestamp = (string) time();
    $signature = sprintf('v0=%s', hash_hmac('sha256', sprintf('v0:%s:%s', $timestamp, $body), MALFORMED_BODY_SLACK_SECRET));

    EnvOverride::run('SLACK_ENABLED', $slackEnabled, fn () => EnvOverride::run('SLACK_SIGNING_SECRET', MALFORMED_BODY_SLACK_SECRET, fn () => $client->request(
        'POST',
        '/api/slack/interactive-endpoint',
        $parameters,
        server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_SIGNATURE' => $signature,
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
        ],
        content: $body,
    )));

    return $client->getResponse()->getStatusCode();
}

it('rejects the whole batch when one id is malformed', function (string $action, string $malformedId): void {
    $this->client->loginUser($this->manager);
    $crawler = malformedBodyBatchPost($this->client, $action, [$this->pendingRequestId, $malformedId]);

    expect($this->client->getResponse()->getStatusCode())->toBe(400)
        ->and($crawler->filter('.error-description')->text())->toBe(MALFORMED_BODY_ID_MESSAGE);

    $this->em->clear();
    expect($this->em->find(LeaveRequest::class, $this->pendingRequestId)->status)->toBe(LeaveRequestStatusEnum::Pending);
})->with([
    'batch-approve',
    'batch-reject',
])->with([
    'not a UUID' => ['1'],
    'empty string' => [''],
]);

it('keeps the batch token check before the id check', function (string $action): void {
    $this->client->loginUser($this->manager);
    malformedBodyBatchPost($this->client, $action, [$this->pendingRequestId, '1'], 'wrong-token');

    expect($this->client->getResponse()->getStatusCode())->toBe(302);

    $this->em->clear();
    expect($this->em->find(LeaveRequest::class, $this->pendingRequestId)->status)->toBe(LeaveRequestStatusEnum::Pending);
})->with([
    'batch-approve',
    'batch-reject',
]);

it('rejects a malformed leave type when the form changes', function (): void {
    $this->client->loginUser($this->regularUser);

    $statusCode = malformedBodyLivePost($this->client, '/app/_components/LeaveRequestForm/updated', [
        'leaveType' => '1',
        'new_leave_request_form.dateRange' => malformedBodyDateRange(),
    ]);

    expect($statusCode)->toBe(400)
        ->and($this->client->getCrawler()->filter('.error-description')->text())->toBe(MALFORMED_BODY_ID_MESSAGE);
});

it('rejects a malformed leave type on a plain re-render', function (): void {
    $this->client->loginUser($this->regularUser);

    $statusCode = malformedBodyLivePost($this->client, '/app/_components/LeaveRequestForm', ['leaveType' => '1']);

    expect($statusCode)->toBe(400)
        ->and($this->client->getCrawler()->filter('.error-description')->text())->toBe(MALFORMED_BODY_ID_MESSAGE);
});

it('keeps an empty leave type', function (?string $leaveType): void {
    $this->client->loginUser($this->regularUser);

    $changed = malformedBodyLivePost($this->client, '/app/_components/LeaveRequestForm/updated', [
        'leaveType' => $leaveType,
        'new_leave_request_form.dateRange' => malformedBodyDateRange(),
    ]);
    $rerendered = malformedBodyLivePost($this->client, '/app/_components/LeaveRequestForm', ['leaveType' => $leaveType]);

    expect($changed)->toBe(200)
        ->and($rerendered)->toBe(200);
})->with([
    'empty string' => [''],
    'null' => [null],
]);

it('rejects a malformed Slack id', function (): void {
    $statusCode = malformedBodySlackPost($this->client, 'leave-request_approved_1', 'true');

    expect($statusCode)->toBe(400)
        ->and(json_decode($this->client->getResponse()->getContent(), true))
        ->toBe(['success' => false, 'message' => MALFORMED_BODY_ID_MESSAGE]);
});

it('keeps Slack off', function (): void {
    expect(malformedBodySlackPost($this->client, 'leave-request_approved_1', 'false'))->toBe(200);
});
