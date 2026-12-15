<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Entity\UserSlackIntegration;
use App\Shared\Enum\LeaveRequestStatusEnum;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DomCrawler\Crawler;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $this->regularUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $this->leaveType = $this->entityManager->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']);
    $this->createdRequests = [];
    $this->createdIntegration = null;
});

afterEach(function (): void {
    foreach ($this->createdRequests as $request) {
        $this->entityManager->remove($request);
    }

    if ($this->createdIntegration instanceof UserSlackIntegration) {
        $this->entityManager->remove($this->createdIntegration);
        $this->admin->slackIntegration = null;
    }

    $this->entityManager->flush();
});

function persistTranslatedUiStringsRequest(
    EntityManagerInterface $entityManager,
    User $user,
    LeaveRequestType $leaveType,
    int $workDays,
    DateTimeImmutable $startDate,
): LeaveRequest {
    $request = new LeaveRequest(
        id: Uuid::uuid4(),
        user: $user,
        status: LeaveRequestStatusEnum::Pending,
        leaveType: $leaveType,
        startDate: $startDate,
        endDate: $startDate->modify(sprintf('+%d days', max(0, $workDays - 1))),
        workDays: $workDays,
    );
    $entityManager->persist($request);

    return $request;
}

function translatedUiStringsText(Crawler $crawler): array
{
    return $crawler->each(static fn ($node): string => trim($node->text()));
}

it('renders the dashboard strings in English', function (): void {
    $fiveDayRequest = persistTranslatedUiStringsRequest(
        $this->entityManager,
        $this->regularUser,
        $this->leaveType,
        5,
        new DateTimeImmutable('+30 days'),
    );
    $oneDayRequest = persistTranslatedUiStringsRequest(
        $this->entityManager,
        $this->regularUser,
        $this->leaveType,
        1,
        new DateTimeImmutable('+40 days'),
    );
    $this->createdRequests = [$fiveDayRequest, $oneDayRequest];

    if (null === $this->admin->slackIntegration) {
        $this->createdIntegration = new UserSlackIntegration($this->admin, 'U-TRANSLATED-UI-STRINGS');
        $this->admin->slackIntegration = $this->createdIntegration;
        $this->entityManager->persist($this->createdIntegration);
    }
    $slackMemberId = $this->admin->slackIntegration->slackMemberId;
    $this->entityManager->flush();

    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/dashboard');
    $swatches = $crawler->filter('.avatar-dropdown-palette-swatch');
    $desktopRows = $crawler->filter('table tbody tr[data-lr-row]');
    $mobileItems = $crawler->filter('.m-request-list .m-request-item');
    $desktopTexts = translatedUiStringsText($desktopRows);
    $mobileTexts = translatedUiStringsText($mobileItems);
    $createdDates = [$fiveDayRequest->startDate->format('M d'), $oneDayRequest->startDate->format('M d')];
    $createdDesktopTexts = array_values(array_filter($desktopTexts, static fn (string $text): bool => str_contains($text, $createdDates[0]) || str_contains($text, $createdDates[1])));
    $createdMobileTexts = array_values(array_filter($mobileTexts, static fn (string $text): bool => str_contains($text, $createdDates[0]) || str_contains($text, $createdDates[1])));
    $findDesktopDuration = static function (Crawler $rows, string $date): string {
        foreach ($rows as $row) {
            $rowCrawler = new Crawler($row);
            if (str_contains($rowCrawler->filter('td')->eq(2)->text(), $date)) {
                return trim($rowCrawler->filter('td')->eq(3)->text());
            }
        }

        throw new RuntimeException(sprintf('No desktop request row found for %s.', $date));
    };
    $findMobileDuration = static function (Crawler $items, string $date): string {
        foreach ($items as $item) {
            $itemCrawler = new Crawler($item);
            if (str_contains($itemCrawler->filter('.m-request-bottom')->text(), $date)) {
                return trim($itemCrawler->filter('.m-request-bottom > span')->last()->text());
            }
        }

        throw new RuntimeException(sprintf('No mobile request item found for %s.', $date));
    };
    $years = (int) new DateTimeImmutable()->format('Y') - (int) $this->admin->contractStartedAt->format('Y');

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('nav.ooo-sidebar-nav')->attr('aria-label'))->toBe('Main navigation')
        ->and($swatches->count())->toBe(4)
        ->and($swatches->eq(0)->attr('aria-label'))->toBe('Warm Teal')
        ->and($swatches->eq(0)->attr('title'))->toBe('Warm Teal')
        ->and($swatches->eq(1)->attr('aria-label'))->toBe('Sage Green')
        ->and($swatches->eq(1)->attr('title'))->toBe('Sage Green')
        ->and($swatches->eq(2)->attr('aria-label'))->toBe('Sunset Warm')
        ->and($swatches->eq(2)->attr('title'))->toBe('Sunset Warm')
        ->and($swatches->eq(3)->attr('aria-label'))->toBe('Soft Lavender')
        ->and($swatches->eq(3)->attr('title'))->toBe('Soft Lavender')
        ->and($findDesktopDuration($desktopRows, $createdDates[0]))->toBe('5 days')
        ->and($findDesktopDuration($desktopRows, $createdDates[1]))->toBe('1 day')
        ->and(array_filter($createdDesktopTexts, static fn (string $text): bool => str_contains($text, 'Pending')))->toHaveCount(2)
        ->and($findMobileDuration($mobileItems, $createdDates[0]))->toBe('5d')
        ->and($findMobileDuration($mobileItems, $createdDates[1]))->toBe('1d')
        ->and(array_filter($createdMobileTexts, static fn (string $text): bool => str_contains($text, 'Pending')))->toHaveCount(2)
        ->and($crawler->filter('.text-secondary-sm')->text())->toBe(sprintf('Slack Member ID: %s', $slackMemberId))
        ->and($crawler->filter('small.d-block.text-meta')->each(static fn ($node): string => trim($node->text())))
        ->toContain(sprintf('%dy', $years));
});

it('renders the avatar alt text in English', function (): void {
    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/organization-chart');
    $avatarAlt = sprintf('%s %s avatar', $this->admin->firstName, $this->admin->lastName);

    expect($crawler->filter('img.avatar-img')->each(static fn ($node): ?string => $node->attr('alt')))
        ->toContain($avatarAlt);
});

it('renders the modal close labels in English', function (): void {
    $this->client->loginUser($this->admin);

    $calendar = $this->client->request('GET', '/app/calendar');
    expect($calendar->filter('#cal-event-close')->attr('aria-label'))->toBe('Close')
        ->and($calendar->filter('#cal-subscribe-close')->attr('aria-label'))->toBe('Close');

    $profile = $this->client->request('GET', '/app/user/profile');
    expect($profile->filter('#slackConfigModal .btn-close')->attr('aria-label'))->toBe('Close')
        ->and($profile->filter('#regenerateConfirmModal .btn-close')->attr('aria-label'))->toBe('Close')
        ->and($profile->filter('#calendarCustomizeModal .btn-close')->attr('aria-label'))->toBe('Close');
});

it('says that Auto holidays cover the countries of the user and the team', function (): void {
    $ownCountryCode = $this->admin->holidayCalendar->countryCode;
    $this->client->loginUser($this->admin);

    $this->client->request('GET', '/app/api/user/calendar/customize');
    $config = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $countryCodes = array_unique(array_column($config['candidateHolidayCalendars'], 'countryCode'));

    $profile = $this->client->request('GET', '/app/user/profile');

    expect($config['selectedHolidayCalendarIds'])->toBeNull()
        ->and($countryCodes)->toContain($ownCountryCode)
        ->and(count($countryCodes))->toBeGreaterThan(1)
        ->and($profile->filter('#calendarCustomizeModal .modal-body > p')->text())
        ->toBe("Leave both sections on auto to always show your current team, plus holidays for your country and your team's countries.")
        ->and($profile->filter('#calendarCustomizeHolidayNote')->text())
        ->toBe("Following holidays for your country and your team's countries automatically.");
});

it('renders the QR code alt text in English', function (): void {
    $this->client->loginUser($this->admin);
    $crawler = $this->client->request('GET', '/app/settings/two-factor/setup');

    expect($crawler->filter('img[alt="QR Code"]')->count())->toBe(1);
});

it('renders the welcome page sponsor text in English', function (): void {
    $crawler = $this->client->request('GET', '/');

    expect($crawler->filter('.supported-by-label')->text())->toBe('Supported by')
        ->and($crawler->filter('.supported-by-subtitle')->text())->toBe('used at fortrabbit');
});
