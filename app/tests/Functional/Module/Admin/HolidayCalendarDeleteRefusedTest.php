<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Infrastructure\Doctrine\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Exception\ForbiddenActionException;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->client->disableReboot();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);

    $this->calendar = new HolidayCalendar(
        id: Uuid::uuid4(),
        countryCode: 'ZU',
        countryName: 'Undeletable',
    );
    $this->entityManager->persist($this->calendar);
    $this->entityManager->flush();

    $this->client->loginUser($admin);
});

afterEach(function (): void {
    $this->entityManager->clear();
    foreach ($this->entityManager->getRepository(HolidayCalendar::class)->findBy(['countryCode' => 'ZU']) as $calendar) {
        $this->entityManager->remove($calendar);
    }
    $this->entityManager->flush();
});

it('refuses a delete request with a valid token before the calendar is deleted', function (): void {
    $crawler = $this->client->request('GET', '/app/dashboard/settings/public-holidays');
    $token = $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
    expect($token)->not->toBeEmpty();

    $this->client->catchExceptions(false);
    $url = sprintf('/app/dashboard/settings/public-holidays/%s/delete', $this->calendar->id->toString());

    expect(fn () => $this->client->request('POST', $url, ['token' => $token]))
        ->toThrow(ForbiddenActionException::class);

    $this->entityManager->clear();
    expect($this->entityManager->find(HolidayCalendar::class, $this->calendar->id))->not->toBeNull();
});

it('refuses a batch delete request before any calendar is deleted', function (): void {
    $this->client->catchExceptions(false);

    expect(fn () => $this->client->request('POST', '/app/dashboard/settings/public-holidays/batch-delete', [
        'batchActionName' => 'batchDelete',
        'batchActionEntityIds' => [$this->calendar->id->toString()],
        'entityFqcn' => HolidayCalendar::class,
        'batchActionCsrfToken' => 'not-checked',
    ]))->toThrow(ForbiddenActionException::class);

    $this->entityManager->clear();
    expect($this->entityManager->find(HolidayCalendar::class, $this->calendar->id))->not->toBeNull();
});
