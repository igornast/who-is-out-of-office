<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Shared\Enum\LeaveRequestStatusEnum;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->requestIds = [];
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

    self::ensureKernelShutdown();
});

function detailAccessUser(string $email): User
{
    return testContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
}

function createDetailAccessRequest(string $ownerEmail, LeaveRequestStatusEnum $status, ?DateTimeImmutable $createdAt = null): string
{
    $em = testContainer()->get(EntityManagerInterface::class);
    $leaveRequest = new LeaveRequest(
        id: Uuid::uuid4(),
        user: detailAccessUser($ownerEmail),
        status: $status,
        leaveType: $em->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']),
        startDate: new DateTimeImmutable('+30 days'),
        endDate: new DateTimeImmutable('+34 days'),
        workDays: 5,
    );
    if (null !== $createdAt) {
        $leaveRequest->setCreatedAt($createdAt);
    }
    $em->persist($leaveRequest);
    $em->flush();

    return $leaveRequest->id->toString();
}

function detailAccessCases(array $people): array
{
    $cases = [];
    foreach ($people as $person => [$email, $openStatusCode, $closedStatusCode]) {
        foreach (LeaveRequestStatusEnum::cases() as $status) {
            $isOpen = in_array($status, [LeaveRequestStatusEnum::Pending, LeaveRequestStatusEnum::Approved], true);
            $cases[sprintf('%s, %s', $person, $status->value)] = [$email, $status, $isOpen ? $openStatusCode : $closedStatusCode];
        }
    }

    return $cases;
}

function detailPageStatusCode(KernelBrowser $client, string $url): int
{
    $client->request('GET', $url);

    return $client->getResponse()->getStatusCode();
}

it('opens the request page only for people who may see the request', function (string $viewerEmail, LeaveRequestStatusEnum $status, int $expectedStatusCode): void {
    $this->requestIds[] = $requestId = createDetailAccessRequest('user@whoisooo.app', $status);
    $this->client->loginUser(detailAccessUser($viewerEmail));

    expect(detailPageStatusCode($this->client, sprintf('/app/dashboard/leave-request/%s', $requestId)))->toBe($expectedStatusCode);
})->with(detailAccessCases([
    'the employee' => ['user@whoisooo.app', 200, 200],
    'their manager' => ['elena.novak@whoisooo.app', 200, 200],
    'an admin' => ['admin@whoisooo.app', 200, 200],
    'another manager' => ['david.kim@whoisooo.app', 200, 403],
    'a colleague' => ['sofia.bergstrom@whoisooo.app', 200, 403],
]));

it('opens the team page only for requests on the team list', function (string $viewerEmail, LeaveRequestStatusEnum $status, int $expectedStatusCode): void {
    $this->requestIds[] = $requestId = createDetailAccessRequest('user@whoisooo.app', $status);
    $this->client->loginUser(detailAccessUser($viewerEmail));

    expect(detailPageStatusCode($this->client, sprintf('/app/dashboard/team/leave-requests/%s', $requestId)))->toBe($expectedStatusCode);
})->with(detailAccessCases([
    'the employee' => ['user@whoisooo.app', 403, 403],
    'their manager' => ['elena.novak@whoisooo.app', 200, 200],
    'an admin' => ['admin@whoisooo.app', 200, 200],
    'another manager' => ['david.kim@whoisooo.app', 403, 403],
    'a colleague' => ['sofia.bergstrom@whoisooo.app', 403, 403],
]));

it('follows the team list for own requests', function (string $ownerEmail, int $teamStatusCode): void {
    $this->requestIds[] = $requestId = createDetailAccessRequest($ownerEmail, LeaveRequestStatusEnum::Rejected);
    $this->client->loginUser(detailAccessUser($ownerEmail));

    expect(detailPageStatusCode($this->client, sprintf('/app/dashboard/team/leave-requests/%s', $requestId)))->toBe($teamStatusCode)
        ->and(detailPageStatusCode($this->client, sprintf('/app/dashboard/leave-request/%s', $requestId)))->toBe(200);
})->with([
    'a manager' => ['elena.novak@whoisooo.app', 403],
    'an admin' => ['admin@whoisooo.app', 200],
]);

it('keeps calendar links working for a colleague', function (): void {
    $this->requestIds[] = createDetailAccessRequest('user@whoisooo.app', LeaveRequestStatusEnum::Pending);
    $this->requestIds[] = createDetailAccessRequest('user@whoisooo.app', LeaveRequestStatusEnum::Approved);
    $this->client->loginUser(detailAccessUser('sofia.bergstrom@whoisooo.app'));

    $this->client->request('GET', '/fc-load-events', [
        'start' => new DateTimeImmutable('today')->format(DateTimeInterface::ATOM),
        'end' => new DateTimeImmutable('+60 days')->format(DateTimeInterface::ATOM),
        'filters' => '{}',
    ]);
    $events = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $detailUrls = array_filter(array_map(static fn (array $event): ?string => $event['extendedProps']['detailUrl'] ?? null, $events));

    foreach ($this->requestIds as $requestId) {
        $requestUrls = array_values(array_filter($detailUrls, static fn (string $url): bool => str_contains($url, $requestId)));

        expect($requestUrls)->toHaveCount(1)
            ->and(detailPageStatusCode($this->client, $requestUrls[0]))->toBe(200);
    }
});

it('keeps dashboard links working for a manager', function (): void {
    $this->requestIds[] = $requestId = createDetailAccessRequest('user@whoisooo.app', LeaveRequestStatusEnum::Pending, new DateTimeImmutable('+1 minute'));
    $this->client->loginUser(detailAccessUser('elena.novak@whoisooo.app'));

    $crawler = $this->client->request('GET', '/app/dashboard');
    $links = $crawler->filter('.dashboard-recent-requests a.table-action-btn')->extract(['href']);

    expect(array_filter($links, static fn (string $link): bool => str_contains($link, $requestId)))->not->toBeEmpty();

    foreach ($links as $link) {
        expect(detailPageStatusCode($this->client, $link))->toBe(200);
    }
});

it('keeps email and Slack links working', function (string $viewerEmail): void {
    $this->requestIds[] = $requestId = createDetailAccessRequest('user@whoisooo.app', LeaveRequestStatusEnum::Rejected);
    $this->client->loginUser(detailAccessUser($viewerEmail));
    $link = testContainer()->get(UrlGeneratorInterface::class)->generate(
        'app_dashboard_app_leave_request_detail',
        ['entityId' => $requestId],
        UrlGeneratorInterface::ABSOLUTE_URL,
    );

    expect(detailPageStatusCode($this->client, $link))->toBe(200);
})->with([
    'the employee' => ['user@whoisooo.app'],
    'their manager' => ['elena.novak@whoisooo.app'],
]);
