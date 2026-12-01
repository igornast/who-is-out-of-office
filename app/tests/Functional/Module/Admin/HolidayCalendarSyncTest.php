<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Repository\PublicHolidayCalendarRepository;
use App\Shared\DTO\DataNager\NagerAvailableCountryDTO;
use App\Shared\DTO\DataNager\NagerPublicHolidayDTO;
use App\Shared\Facade\DateNagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

class HolidayCalendarSyncFakeDateNager implements DateNagerInterface
{
    public array $holidaysByYear = [];

    public array $calls = [];

    public function getHolidaysForCountry(string $country, int $year): array
    {
        $this->calls[] = [$country, $year];

        return $this->holidaysByYear[$year] ?? [];
    }

    public function getAvailableCountries(): array
    {
        return [
            new NagerAvailableCountryDTO('ZX', 'Testland'),
            new NagerAvailableCountryDTO('ZY', 'Otherland'),
        ];
    }
}

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->client->disableReboot();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $this->regularUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $this->fakeDateNager = new HolidayCalendarSyncFakeDateNager();
    static::getContainer()->set(DateNagerInterface::class, $this->fakeDateNager);

    $this->calendar = new HolidayCalendar(
        id: Uuid::uuid4(),
        countryCode: 'ZX',
        countryName: 'Testland',
    );
    $this->entityManager->persist($this->calendar);
    $this->entityManager->flush();
});

afterEach(function (): void {
    $this->entityManager->clear();
    $repository = static::getContainer()->get(PublicHolidayCalendarRepository::class);
    foreach (['ZX', 'ZY'] as $countryCode) {
        $calendar = $repository->findByCountryCode($countryCode);
        if (null !== $calendar) {
            $repository->delete($calendar->id->toString());
        }
    }
});

dataset('unallowedSyncYears', function (): array {
    $currentYear = (int) date('Y');

    return [$currentYear - 1, $currentYear + 2, null];
});

it('offers a sync action for the current and the next year only', function (): void {
    $currentYear = (int) date('Y');
    $nextYear = $currentYear + 1;

    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/dashboard/settings/public-holidays');
    $row = $crawler->filter(sprintf('tr[data-id="%s"]', $this->calendar->id->toString()));

    expect($row->filter(sprintf('form[action*="year=%d"]', $currentYear))->count())->toBe(1)
        ->and($row->filter(sprintf('form[action*="year=%d"]', $nextYear))->count())->toBe(1)
        ->and($row->filter(sprintf('form[action*="year=%d"]', $currentYear - 1))->count())->toBe(0)
        ->and($crawler->text())->toContain(sprintf('Sync %d', $currentYear))
        ->and($crawler->text())->toContain(sprintf('Sync %d', $nextYear))
        ->and($crawler->text())->not->toContain('Sync Now');
});

it('syncs the next year from the list, repeatedly, without duplicates and with name updates', function (): void {
    $currentYear = (int) date('Y');
    $nextYear = $currentYear + 1;
    $this->fakeDateNager->holidaysByYear[$nextYear] = [
        new NagerPublicHolidayDTO(new DateTimeImmutable(sprintf('%d-05-01', $nextYear)), 'Labour Day', 'Labour Day'),
        new NagerPublicHolidayDTO(new DateTimeImmutable(sprintf('%d-12-25', $nextYear)), 'Christmas Day', 'Christmas Day'),
    ];

    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/dashboard/settings/public-holidays');
    $row = $crawler->filter(sprintf('tr[data-id="%s"]', $this->calendar->id->toString()));
    $action = $row->filter(sprintf('form[action*="year=%d"]', $nextYear))->attr('action');

    $this->client->request('POST', $action);
    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($this->client->getResponse()->headers->get('Location'))->not->toContain('year=');
    $this->client->followRedirect();
    expect($this->client->getResponse()->getContent())->toContain(sprintf('Holidays for Testland (%d) synced successfully.', $nextYear));

    $this->entityManager->clear();
    $repository = static::getContainer()->get(PublicHolidayCalendarRepository::class);
    $calendar = $repository->findByCountryCode('ZX');
    expect($calendar)->not->toBeNull()
        ->and($calendar->holidays)->toHaveCount(2)
        ->and($calendar->lastSyncedYear)->toBe($nextYear)
        ->and($this->fakeDateNager->calls)->toContain(['ZX', $nextYear]);
    $firstIds = array_map(fn ($holiday) => $holiday->id, $calendar->holidays);
    sort($firstIds);

    $this->client->request('POST', $action);
    expect($this->client->getResponse()->getStatusCode())->toBe(302);
    $this->entityManager->clear();
    $calendar = $repository->findByCountryCode('ZX');
    $secondIds = array_map(fn ($holiday) => $holiday->id, $calendar->holidays);
    sort($secondIds);
    expect($calendar->holidays)->toHaveCount(2)
        ->and($secondIds)->toBe($firstIds);

    $this->fakeDateNager->holidaysByYear[$nextYear][0] = new NagerPublicHolidayDTO(
        new DateTimeImmutable(sprintf('%d-05-01', $nextYear)),
        'Workers Day',
        'Labour Day',
    );
    $this->client->request('POST', $action);
    expect($this->client->getResponse()->getStatusCode())->toBe(302);
    $this->entityManager->clear();
    $calendar = $repository->findByCountryCode('ZX');
    $holidayIds = array_map(fn ($holiday) => $holiday->id, $calendar->holidays);
    sort($holidayIds);
    $descriptions = array_map(fn ($holiday) => $holiday->description, $calendar->holidays);
    expect($calendar->holidays)->toHaveCount(2)
        ->and($holidayIds)->toBe($firstIds)
        ->and($descriptions)->toContain('Workers Day');
});

it('the import page offers only the current and the next year', function (): void {
    $currentYear = (int) date('Y');
    $nextYear = $currentYear + 1;

    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/settings/public-holidays/import');
    $years = $crawler->filter('select[name="holiday_calendar_import_form[year]"] option')->each(
        fn ($option): ?string => $option->attr('value'),
    );

    expect($years)->toBe([(string) $currentYear, (string) $nextYear])
        ->and($crawler->filter('select[name="holiday_calendar_import_form[year]"] option[selected="selected"]')->attr('value'))
        ->toBe((string) $currentYear);
});

it('imports the next year from the import page', function (): void {
    $nextYear = (int) date('Y') + 1;
    $this->fakeDateNager->holidaysByYear[$nextYear] = [
        new NagerPublicHolidayDTO(new DateTimeImmutable(sprintf('%d-05-01', $nextYear)), 'Labour Day', 'Labour Day'),
    ];

    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/settings/public-holidays/import');
    $form = $crawler->selectButton('Import')->form();
    $form->setValues([
        'holiday_calendar_import_form[country]' => 'ZY|Otherland',
        'holiday_calendar_import_form[year]' => (string) $nextYear,
    ]);
    $this->client->submit($form);

    expect($this->client->getResponse()->getStatusCode())->toBe(302);
    $this->entityManager->clear();
    $repository = static::getContainer()->get(PublicHolidayCalendarRepository::class);
    $calendar = $repository->findByCountryCode('ZY');
    expect($calendar)->not->toBeNull()
        ->and($calendar->holidays)->toHaveCount(1)
        ->and($calendar->holidays[0]->date->format('Y'))->toBe((string) $nextYear)
        ->and($this->fakeDateNager->calls)->toContain(['ZY', $nextYear]);
});

it('rejects a past year posted to the import page', function (): void {
    $pastYear = (int) date('Y') - 1;

    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/settings/public-holidays/import');
    $form = $crawler->selectButton('Import')->form();
    $form->disableValidation();
    $form->setValues([
        'holiday_calendar_import_form[country]' => 'ZY|Otherland',
        'holiday_calendar_import_form[year]' => (string) $pastYear,
    ]);
    $crawler = $this->client->submit($form);

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('label[for="holiday_calendar_import_form_year"] ~ .invalid-feedback')->count())->toBeGreaterThan(0);
    $this->entityManager->clear();
    expect(static::getContainer()->get(PublicHolidayCalendarRepository::class)->findByCountryCode('ZY'))->toBeNull()
        ->and($this->fakeDateNager->calls)->toBeEmpty();
});

dataset('emptyImportYears', [null, '']);

it('shows a form error for an empty or missing year', function (?string $year): void {
    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/settings/public-holidays/import');
    $token = $crawler->filter('input[name="holiday_calendar_import_form[_token]"]')->attr('value');
    $values = [
        'country' => 'ZY|Otherland',
        '_token' => $token,
    ];
    if (null !== $year) {
        $values['year'] = $year;
    }
    $crawler = $this->client->request('POST', '/app/settings/public-holidays/import', [
        'holiday_calendar_import_form' => $values,
    ]);

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('label[for="holiday_calendar_import_form_year"] ~ .invalid-feedback')->count())->toBeGreaterThan(0);
    $this->entityManager->clear();
    expect(static::getContainer()->get(PublicHolidayCalendarRepository::class)->findByCountryCode('ZY'))->toBeNull()
        ->and($this->fakeDateNager->calls)->toBeEmpty();
})->with('emptyImportYears');

it('rejects a year that is not syncable on the server and syncs nothing', function (?int $year): void {
    $currentYear = (int) date('Y');
    $nextYear = $currentYear + 1;
    $url = sprintf('/app/dashboard/settings/public-holidays/%s/sync', $this->calendar->id->toString());
    if (null !== $year) {
        $url .= sprintf('?year=%d', $year);
    }

    $this->client->loginUser($this->admin);
    $this->client->request('POST', $url);

    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($this->client->getResponse()->headers->get('Location'))->not->toContain('year=');
    $this->client->followRedirect();
    expect($this->client->getResponse()->getContent())
        ->toContain(sprintf('Holidays can only be synced for %d or %d.', $currentYear, $nextYear));
    $this->entityManager->clear();
    $calendar = static::getContainer()->get(PublicHolidayCalendarRepository::class)->findByCountryCode('ZX');
    expect($this->fakeDateNager->calls)->toBeEmpty()
        ->and($calendar->holidays)->toBeEmpty();
})->with('unallowedSyncYears');

it('rejects GET and regular users on the sync route', function (): void {
    $url = sprintf('/app/dashboard/settings/public-holidays/%s/sync', $this->calendar->id->toString());

    $this->client->loginUser($this->admin);
    $this->client->request('GET', $url);
    expect($this->client->getResponse()->getStatusCode())->toBe(405);

    $this->client = static::createClient();
    $this->client->loginUser($this->regularUser);
    $this->client->request('POST', $url);
    expect($this->client->getResponse()->getStatusCode())->toBe(403);
});
