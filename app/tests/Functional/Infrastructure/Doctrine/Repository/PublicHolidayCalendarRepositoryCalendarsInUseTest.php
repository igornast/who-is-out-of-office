<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Repository\PublicHolidayCalendarRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    static::bootKernel();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->connection = $this->entityManager->getConnection();
    $this->repository = static::getContainer()->get(PublicHolidayCalendarRepository::class);

    $this->entityManager->persist(new HolidayCalendar(Uuid::uuid4(), 'ZP', 'Alpha Land'));
    $this->entityManager->persist(new HolidayCalendar(Uuid::uuid4(), 'ZQ', 'Zulu Land', isActive: false));
    $this->zrCalendar = new HolidayCalendar(Uuid::uuid4(), 'ZR', 'Active User Land', isActive: false);
    $this->zsCalendar = new HolidayCalendar(Uuid::uuid4(), 'ZS', 'Inactive User Land', isActive: false);
    $this->ztCalendar = new HolidayCalendar(Uuid::uuid4(), 'ZT', 'Unused Land', isActive: false);
    $this->entityManager->persist($this->zrCalendar);
    $this->entityManager->persist($this->zsCalendar);
    $this->entityManager->persist($this->ztCalendar);
    $this->entityManager->persist(new User(
        Uuid::uuid4(),
        'Active',
        'Calendar User',
        'calendar-in-use-zr@test.local',
        'password',
        isActive: true,
        holidayCalendar: $this->zrCalendar,
    ));
    $this->entityManager->persist(new User(
        Uuid::uuid4(),
        'Inactive',
        'Calendar User',
        'calendar-in-use-zs@test.local',
        'password',
        isActive: false,
        holidayCalendar: $this->zsCalendar,
    ));
    $this->entityManager->flush();
});

afterEach(function (): void {
    $this->connection->executeStatement('DELETE FROM user WHERE email IN (?, ?, ?, ?)', ['calendar-in-use-zp@test.local', 'calendar-in-use-zq@test.local', 'calendar-in-use-zr@test.local', 'calendar-in-use-zs@test.local']);
    $this->connection->executeStatement('DELETE FROM holiday_calendar WHERE country_code IN (?, ?, ?, ?, ?)', ['ZP', 'ZQ', 'ZR', 'ZS', 'ZT']);
    static::ensureKernelShutdown();
});

it('finds calendars by country code whether active or not', function (): void {
    $calendars = $this->repository->findByCountryCodes(['ZP', 'ZQ']);

    expect(array_map(fn ($calendar) => $calendar->countryCode, $calendars))->toBe(['ZP', 'ZQ']);
});

it('finds only the requested country codes', function (): void {
    $calendars = $this->repository->findByCountryCodes(['ZQ']);

    expect(array_map(fn ($calendar) => $calendar->countryCode, $calendars))->toBe(['ZQ']);
});

it('returns no calendars for no country codes', function (): void {
    expect($this->repository->findByCountryCodes([]))->toBe([]);
});

it('returns active calendars even when nobody has them selected', function (): void {
    $calendars = array_filter(
        $this->repository->findActiveOrSelectedByUser(),
        fn ($calendar): bool => in_array($calendar->countryCode, ['ZP', 'ZQ', 'ZR', 'ZS', 'ZT'], true),
    );

    expect(array_column($calendars, 'countryCode'))->toContain('ZP');
});

it('returns an inactive calendar that a user still has selected', function (): void {
    $calendars = array_filter(
        $this->repository->findActiveOrSelectedByUser(),
        fn ($calendar): bool => in_array($calendar->countryCode, ['ZP', 'ZQ', 'ZR', 'ZS', 'ZT'], true),
    );

    expect(array_column($calendars, 'countryCode'))->toContain('ZR');
});

it('returns an inactive calendar selected only by an inactive user', function (): void {
    $calendars = array_filter(
        $this->repository->findActiveOrSelectedByUser(),
        fn ($calendar): bool => in_array($calendar->countryCode, ['ZP', 'ZQ', 'ZR', 'ZS', 'ZT'], true),
    );

    expect(array_column($calendars, 'countryCode'))->toContain('ZS');
});

it('leaves out an inactive calendar nobody has selected', function (): void {
    $calendars = array_filter(
        $this->repository->findActiveOrSelectedByUser(),
        fn ($calendar): bool => in_array($calendar->countryCode, ['ZP', 'ZQ', 'ZR', 'ZS', 'ZT'], true),
    );

    expect(array_column($calendars, 'countryCode'))->not->toContain('ZT');
});
