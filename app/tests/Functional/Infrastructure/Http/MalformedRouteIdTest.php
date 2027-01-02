<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Http\EventSubscriber\MalformedIdSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\HttpKernel\KernelEvents;

const MALFORMED_ROUTE_ID_MESSAGE = 'The ID in this request has the wrong format.';
const MALFORMED_ROUTE_ID_UNKNOWN = '11111111-1111-4111-8111-111111111111';

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->client->disableReboot();
    $this->em = static::getContainer()->get(EntityManagerInterface::class);
    $this->admin = $this->em->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $this->regularUser = $this->em->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
});

it('runs before EasyAdmin loads the entity and after the permission check', function (): void {
    expect(MalformedIdSubscriber::getSubscribedEvents())->toBe([
        KernelEvents::REQUEST => ['onKernelRequest', 2],
        KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', -10001],
        KernelEvents::EXCEPTION => ['onKernelException', 10],
    ]);
});

it('answers 400 on every route with an id', function (): void {
    $this->client->loginUser($this->admin);
    $router = static::getContainer()->get('router');
    $statusCodes = [];
    foreach ($router->getRouteCollection()->all() as $name => $route) {
        $variables = $route->compile()->getPathVariables();
        if ([] === array_intersect($variables, ['entityId', 'id', 'userId'])) {
            continue;
        }
        $this->client->request($route->getMethods()[0] ?? 'GET', $router->generate($name, array_fill_keys($variables, '1')));
        $statusCodes[$name] = $this->client->getResponse()->getStatusCode();
    }

    expect($statusCodes)->not->toBeEmpty()
        ->and(array_filter($statusCodes, static fn (int $code): bool => 400 !== $code))->toBe([]);
});

it('shows the error page', function (string $url): void {
    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', $url);

    expect($this->client->getResponse()->getStatusCode())->toBe(400)
        ->and($crawler->filter('.error-title')->text())->toBe('Invalid ID')
        ->and($crawler->filter('.error-description')->text())->toBe(MALFORMED_ROUTE_ID_MESSAGE);
})->with([
    '/app/dashboard/leave-request/1',
    '/app/my-organization/1/balance-history',
]);

it('covers forwarded routes', function (): void {
    $this->client->loginUser($this->admin);
    $this->client->request('GET', '/app/dashboard?routeName=app_user_adjust_balance&routeParams[id]=1');

    expect($this->client->getResponse()->getStatusCode())->toBe(400);
});

it('answers JSON to the action buttons', function (string $url): void {
    $this->client->loginUser($this->admin);
    $this->client->request('POST', $url, server: ['HTTP_ACCEPT' => 'application/json']);

    expect($this->client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($this->client->getResponse()->getContent(), true))
        ->toBe(['success' => false, 'message' => MALFORMED_ROUTE_ID_MESSAGE]);
})->with([
    '/app/leave-request/1/approve',
    '/app/user/1/reset-password',
]);

it('answers JSON on the calendar feed', function (): void {
    $this->client->request('GET', '/api/calendar/1/abc.ics');

    expect($this->client->getResponse()->getStatusCode())->toBe(400)
        ->and(json_decode($this->client->getResponse()->getContent(), true))
        ->toBe(['success' => false, 'message' => MALFORMED_ROUTE_ID_MESSAGE]);
});

it('keeps the login redirect', function (string $url): void {
    $this->client->request('GET', $url);

    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($this->client->getResponse()->headers->get('Location'))->toEndWith('/login');
})->with([
    '/app/dashboard/leave-request/1',
    '/app/my-organization/1/balance-history',
]);

it('keeps the permission check', function (string $method, string $url): void {
    $this->client->loginUser($this->regularUser);
    $this->client->request($method, $url);

    expect($this->client->getResponse()->getStatusCode())->toBe(403);
})->with([
    ['POST', '/app/user/1/reset-password'],
    ['GET', '/app/my-organization/1/balance-history'],
]);

it('keeps unknown ids', function (): void {
    $this->client->request('GET', sprintf('/api/calendar/%s/abc.ics', MALFORMED_ROUTE_ID_UNKNOWN));
    $feedStatus = $this->client->getResponse()->getStatusCode();

    $this->client->loginUser($this->admin);
    $this->client->request('GET', sprintf('/app/dashboard/leave-request/%s', MALFORMED_ROUTE_ID_UNKNOWN));
    $detailStatus = $this->client->getResponse()->getStatusCode();

    $this->client->request('POST', sprintf('/app/leave-request/%s/approve', MALFORMED_ROUTE_ID_UNKNOWN));
    $approveStatus = $this->client->getResponse()->getStatusCode();

    expect($detailStatus)->toBe(404)
        ->and($approveStatus)->toBe(404)
        ->and($feedStatus)->toBe(403);
});

it('accepts an uppercase UUID', function (): void {
    $this->client->loginUser($this->admin);
    $this->client->request('GET', sprintf('/app/my-organization/%s/balance-history', strtoupper($this->regularUser->id->toString())));

    expect($this->client->getResponse()->getStatusCode())->toBe(200);
});

it('writes no error to the request log for a malformed route id', function (): void {
    $logs = new TestHandler();
    static::getContainer()->get('monolog.logger.request')->pushHandler($logs);

    $this->client->loginUser($this->admin);
    $this->client->request('GET', '/app/dashboard/leave-request/1');

    $errors = array_filter($logs->getRecords(), static fn (LogRecord $record): bool => Level::Error->includes($record->level));

    expect($this->client->getResponse()->getStatusCode())->toBe(400)
        ->and(array_map(static fn (LogRecord $record): string => $record->message, array_values($errors)))->toBe([]);
});

it('keeps a broken stored value a logged 500', function (): void {
    $connection = $this->em->getConnection();
    $userId = $this->regularUser->id->toString();
    $connection->executeStatement(
        'INSERT INTO leave_period (id, user_id, start_date, end_date, allowance_granted, opening_balance, closing_balance, closed_at, created_at, updated_at)
        SELECT ?, user_id, ?, ?, allowance_granted, opening_balance, closing_balance, ?, created_at, updated_at
        FROM leave_period WHERE user_id = ? LIMIT 1',
        ['broken-stored-id', '2001-01-01', '2002-01-01', '2002-01-01 00:00:00', $userId],
    );

    try {
        $logs = new TestHandler();
        static::getContainer()->get('monolog.logger.request')->pushHandler($logs);

        $this->client->loginUser($this->admin);
        $this->client->request('GET', sprintf('/app/my-organization/%s/balance-history', $userId));

        expect($this->client->getResponse()->getStatusCode())->toBe(500)
            ->and($logs->hasCriticalThatContains('ValueNotConvertible'))->toBeTrue()
            ->and($this->client->getResponse()->getContent())->not->toContain(MALFORMED_ROUTE_ID_MESSAGE);
    } finally {
        $connection->executeStatement('DELETE FROM leave_period WHERE id = ?', ['broken-stored-id']);
    }
});
