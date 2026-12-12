<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Shared\Enum\LeaveRequestStatusEnum;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    static::bootKernel();

    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->regularUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $leaveType = $this->entityManager->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']);

    $this->pendingRequest = new LeaveRequest(
        id: Uuid::uuid4(),
        user: $this->regularUser,
        status: LeaveRequestStatusEnum::Pending,
        leaveType: $leaveType,
        startDate: new DateTimeImmutable('+30 days'),
        endDate: new DateTimeImmutable('+34 days'),
        workDays: 5,
    );
    $this->entityManager->persist($this->pendingRequest);
    $this->entityManager->flush();
});

afterEach(function (): void {
    $request = $this->entityManager->find(LeaveRequest::class, $this->pendingRequest->id);
    if ($request instanceof LeaveRequest) {
        $this->entityManager->remove($request);
        $this->entityManager->flush();
    }

    self::ensureKernelShutdown();
});

function dashboardActionUrlSelector(string $requestId): string
{
    return sprintf('.table-action-btn.approve[data-lr-url*="%s"]', $requestId);
}

function openDashboardRequestAction(Symfony\Component\Panther\Client $client, string $requestId): void
{
    $client->waitForVisibility('.ooo-sidebar');
    $client->waitForVisibility(dashboardActionUrlSelector($requestId));
    $client->executeScript(sprintf(
        'window.__testRow = document.querySelector(%s).closest("[data-lr-row]"); document.querySelector(%s).click();',
        json_encode(dashboardActionUrlSelector($requestId), JSON_THROW_ON_ERROR),
        json_encode(dashboardActionUrlSelector($requestId), JSON_THROW_ON_ERROR),
    ));
    $client->waitForVisibility('#action-confirm-modal.show [data-modal="confirm"]');
}

function confirmDashboardRequestAction(Symfony\Component\Panther\Client $client): void
{
    $client->executeScript('document.querySelector("#action-confirm-modal [data-modal=confirm]").click();');
}

function dashboardRowStatus(Symfony\Component\Panther\Client $client): string
{
    return (string) $client->executeScript('return window.__testRow.querySelector(".status-badge").textContent.trim();');
}

function waitForDashboardRowStatus(Symfony\Component\Panther\Client $client, string $status): void
{
    $client->wait(5)->until(static fn (): bool => $status === dashboardRowStatus($client));
}

function reloadDashboardForAction(Symfony\Component\Panther\Client $client): void
{
    $client->request('GET', '/app/dashboard');
    $client->waitForVisibility('.ooo-sidebar');
}

it('shows the translated status label after approving from the dashboard', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    waitForDashboardRowStatus($client, 'Approved');

    $this->entityManager->clear();
    $updatedRequest = $this->entityManager->find(LeaveRequest::class, $this->pendingRequest->id);

    expect($updatedRequest->status)->toBe(LeaveRequestStatusEnum::Approved);
});

it('uses the statusLabel from the response', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->waitForVisibility('.ooo-sidebar');
    $client->executeScript(<<<'JS'
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({
            success: true,
            message: 'ok',
            status: 'approved',
            statusLabel: 'Label from server',
        }), {status: 200, headers: {'Content-Type': 'application/json'}}));
        JS);

    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    waitForDashboardRowStatus($client, 'Label from server');

    expect(dashboardRowStatus($client))->toBe('Label from server');
});

it('falls back to the capitalised status when statusLabel is missing', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->waitForVisibility('.ooo-sidebar');
    $client->executeScript(<<<'JS'
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({
            success: true,
            message: 'ok',
            status: 'approved',
        }), {status: 200, headers: {'Content-Type': 'application/json'}}));
        JS);

    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    waitForDashboardRowStatus($client, 'Approved');

    expect(dashboardRowStatus($client))->toBe('Approved');
});

it('shows the translated network error toast', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->waitForVisibility('.ooo-sidebar');
    $client->executeScript(<<<'JS'
        const actionConfirm = document.querySelector('[data-controller="action-confirm"]');
        actionConfirm.dataset.errorNetwork = 'Network text from template';
        window.fetch = () => Promise.reject(new TypeError('offline'));
        JS);

    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    $client->waitForVisibility('.widget-toast--visible');

    expect($client->getCrawler()->filter('.widget-toast--visible')->text())->toBe('Network text from template');

    reloadDashboardForAction($client);
    $client->executeScript(<<<'JS'
        document.querySelector('[data-controller="action-confirm"]').removeAttribute('data-error-network');
        window.fetch = () => Promise.reject(new TypeError('offline'));
        JS);
    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    $client->waitForVisibility('.widget-toast--visible');

    expect($client->getCrawler()->filter('.widget-toast--visible')->text())->toBe('Network error. Please try again.');
});

it('shows the translated generic error toast', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->waitForVisibility('.ooo-sidebar');
    $client->executeScript(<<<'JS'
        const actionConfirm = document.querySelector('[data-controller="action-confirm"]');
        actionConfirm.dataset.errorGeneric = 'Generic text from template';
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({success: false}), {
            status: 422,
            headers: {'Content-Type': 'application/json'},
        }));
        JS);

    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    $client->waitForVisibility('.widget-toast--visible');

    expect($client->getCrawler()->filter('.widget-toast--visible')->text())->toBe('Generic text from template');

    reloadDashboardForAction($client);
    $client->executeScript(<<<'JS'
        document.querySelector('[data-controller="action-confirm"]').removeAttribute('data-error-generic');
        window.fetch = () => Promise.resolve(new Response(JSON.stringify({success: false}), {
            status: 422,
            headers: {'Content-Type': 'application/json'},
        }));
        JS);
    openDashboardRequestAction($client, $this->pendingRequest->id->toString());
    confirmDashboardRequestAction($client);
    $client->waitForVisibility('.widget-toast--visible');

    expect($client->getCrawler()->filter('.widget-toast--visible')->text())->toBe('Something went wrong.');
});

it('renders the error texts from the translations', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
    $client->waitForVisibility('.ooo-sidebar');

    expect($client->executeScript('return document.querySelector("[data-controller=action-confirm]").dataset.errorGeneric;'))
        ->toBe('Something went wrong.')
        ->and($client->executeScript('return document.querySelector("[data-controller=action-confirm]").dataset.errorNetwork;'))
        ->toBe('Network error. Please try again.');
});
