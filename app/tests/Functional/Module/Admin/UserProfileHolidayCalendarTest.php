<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Infrastructure\Doctrine\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'felix.braun@whoisooo.app']);

    expect($this->user)->toBeInstanceOf(User::class);

    $this->originalCalendarId = $this->user->holidayCalendar?->id;
    expect($this->originalCalendarId)->not->toBeNull();

    $this->temporaryCalendarId = null;
    $this->client->loginUser($this->user);
    $this->crawler = $this->client->request('GET', '/app/user/profile');
});

afterEach(function (): void {
    $this->entityManager->clear();
    $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'felix.braun@whoisooo.app']);
    $user->firstName = 'Felix';
    $user->holidayCalendar = $this->entityManager->find(HolidayCalendar::class, $this->originalCalendarId);
    $user->subdivisionCode = 'DE-BY';
    $this->entityManager->flush();

    if (null !== $this->temporaryCalendarId) {
        $temporaryCalendar = $this->entityManager->find(HolidayCalendar::class, $this->temporaryCalendarId);

        if (null !== $temporaryCalendar) {
            $this->entityManager->remove($temporaryCalendar);
            $this->entityManager->flush();
        }
    }
});

it('renders the holiday calendar select as optional', function (): void {
    expect($this->crawler->filter('#user_profile_holidayCalendar')->count())->toBe(1)
        ->and($this->crawler->filter('#user_profile_holidayCalendar')->attr('required'))->toBeNull();
});

it('clears the region when the holiday calendar is emptied', function (): void {
    $form = $this->crawler->selectButton('Save Changes')->form();
    $form['user_profile[firstName]'] = 'Felixa';
    $form['user_profile[holidayCalendar]']->select('');
    $this->client->submit($form);

    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'felix.braun@whoisooo.app']);

    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($reloadedUser->firstName)->toBe('Felixa')
        ->and($reloadedUser->holidayCalendar)->toBeNull()
        ->and($reloadedUser->subdivisionCode)->toBeNull();
});

it('keeps the region when only the first name changes', function (): void {
    $form = $this->crawler->selectButton('Save Changes')->form();
    $form['user_profile[firstName]'] = 'Felixa';
    $this->client->submit($form);

    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'felix.braun@whoisooo.app']);

    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($reloadedUser->holidayCalendar?->id->toString())->toBe($this->originalCalendarId->toString())
        ->and($reloadedUser->subdivisionCode)->toBe('DE-BY');
});

it('keeps an inactive current calendar and its region when only the first name changes', function (): void {
    $inactiveCalendar = new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'ZY', countryName: 'Inactive Testland', isActive: false);
    $this->entityManager->persist($inactiveCalendar);
    $this->temporaryCalendarId = $inactiveCalendar->id;
    $this->user->holidayCalendar = $inactiveCalendar;
    $this->user->subdivisionCode = 'ZY-A';
    $this->entityManager->flush();

    $crawler = $this->client->request('GET', '/app/user/profile');
    $form = $crawler->selectButton('Save Changes')->form();
    $form['user_profile[firstName]'] = 'Felixa';
    $this->client->submit($form);

    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'felix.braun@whoisooo.app']);

    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($reloadedUser->firstName)->toBe('Felixa')
        ->and($reloadedUser->holidayCalendar?->id->toString())->toBe($inactiveCalendar->id->toString())
        ->and($reloadedUser->subdivisionCode)->toBe('ZY-A');
});
