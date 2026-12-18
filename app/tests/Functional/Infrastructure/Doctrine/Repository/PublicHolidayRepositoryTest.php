<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Repository\PublicHolidayRepository;

beforeEach(function (): void {
    static::bootKernel();
    $this->repository = static::getContainer()->get(PublicHolidayRepository::class);
    $this->yearStart = new DateTimeImmutable(date('Y').'-01-01');
    $this->yearEnd = new DateTimeImmutable(date('Y').'-12-31');
});

it('returns global and matching regional holidays for subdivision code', function (): void {
    $results = $this->repository->findBetweenDatesForCountryCode(
        $this->yearStart,
        $this->yearEnd,
        'DE',
        'DE-BY',
    );

    $descriptions = array_map(fn ($dto) => $dto->description, $results);

    expect($descriptions)->toContain('Tag der Deutschen Einheit')
        ->and($descriptions)->toContain('Heilige Drei Könige')
        ->and($descriptions)->not->toContain('Mariä Himmelfahrt');
});

it('excludes regional holidays not matching subdivision code', function (): void {
    $results = $this->repository->findBetweenDatesForCountryCode(
        $this->yearStart,
        $this->yearEnd,
        'DE',
        'DE-SL',
    );

    $descriptions = array_map(fn ($dto) => $dto->description, $results);

    expect($descriptions)->toContain('Tag der Deutschen Einheit')
        ->and($descriptions)->toContain('Mariä Himmelfahrt')
        ->and($descriptions)->not->toContain('Heilige Drei Könige');
});

it('groups only national holidays for users without a region', function (): void {
    $results = $this->repository->findBetweenDatesGroupedByUser(
        new DateTimeImmutable(sprintf('%s-01-06', date('Y'))),
        new DateTimeImmutable(sprintf('%s-01-06', date('Y'))),
    );

    $marco = array_find($results, fn ($dto) => 'marco.rossi@whoisooo.app' === $dto->user->email);

    expect($marco)->toBeNull();

    $results = $this->repository->findBetweenDatesGroupedByUser(
        new DateTimeImmutable(sprintf('%s-10-03', date('Y'))),
        new DateTimeImmutable(sprintf('%s-10-03', date('Y'))),
    );

    $marco = array_find($results, fn ($dto) => 'marco.rossi@whoisooo.app' === $dto->user->email);

    expect($marco)->not->toBeNull()
        ->and(array_map(fn ($holiday) => $holiday->description, $marco->holidays))
        ->toContain('Tag der Deutschen Einheit');
});

it('groups national and matching regional holidays for users with a region', function (): void {
    $results = $this->repository->findBetweenDatesGroupedByUser(
        new DateTimeImmutable(sprintf('%s-01-06', date('Y'))),
        new DateTimeImmutable(sprintf('%s-01-06', date('Y'))),
    );

    $manager = array_find($results, fn ($dto) => 'manager@whoisooo.app' === $dto->user->email);

    expect($manager)->not->toBeNull()
        ->and(array_map(fn ($holiday) => $holiday->description, $manager->holidays))
        ->toContain('Heilige Drei Könige');

    $results = $this->repository->findBetweenDatesGroupedByUser(
        new DateTimeImmutable(sprintf('%s-08-15', date('Y'))),
        new DateTimeImmutable(sprintf('%s-08-15', date('Y'))),
    );

    $manager = array_find($results, fn ($dto) => 'manager@whoisooo.app' === $dto->user->email);

    expect($manager)->toBeNull();
});

it('returns only national holidays when no subdivision code is provided', function (): void {
    $results = $this->repository->findBetweenDatesForCountryCode(
        $this->yearStart,
        $this->yearEnd,
        'DE',
    );

    $descriptions = array_map(fn ($dto) => $dto->description, $results);

    expect($descriptions)->toContain('Tag der Deutschen Einheit')
        ->and($descriptions)->not->toContain('Heilige Drei Könige')
        ->and($descriptions)->not->toContain('Mariä Himmelfahrt');
});
