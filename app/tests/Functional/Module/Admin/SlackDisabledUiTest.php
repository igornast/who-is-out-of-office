<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Entity\SlackAdminToken;
use App\Infrastructure\Doctrine\Entity\UserSlackIntegration;
use App\Tests\_fixtures\EnvOverride;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

const APP_SETTINGS_SLACK_SELECTORS = [
    'input[name="app_settings_form[slackStatusSyncEnabled]"]',
    'input[name="app_settings_form[skipWeekendHolidays]"]',
    'select[name="app_settings_form[weeklyDigestDay]"]',
    'input[name="app_settings_form[weeklyDigestTime]"]',
    'select[name="app_settings_form[weeklyDigestTimezone]"]',
    'select[name="app_settings_form[slackRequestMode]"]',
];

it('hides the Slack and weekly digest settings when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $admin = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $crawler = $client->request('GET', '/app/settings');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($crawler->filter('input[name="app_settings_form[organizationName]"]')->count())->toBe(1);

        foreach (APP_SETTINGS_SLACK_SELECTORS as $selector) {
            expect($crawler->filter($selector)->count())->toBe(0);
        }

        $mcpCard = $crawler->filterXPath('//div[contains(concat(" ", normalize-space(@class), " "), " settings-card ")][.//h3[normalize-space()="MCP Access"]]');

        expect($mcpCard->count())->toBe(1)
            ->and($mcpCard->filter('input[name="app_settings_form[mcpEnabled]"]')->count())->toBe(1);
    });
});

it('shows the Slack and weekly digest settings by default', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $admin = static::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client->loginUser($admin);

    $crawler = $client->request('GET', '/app/settings');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('input[name="app_settings_form[organizationName]"]')->count())->toBe(1);

    foreach (APP_SETTINGS_SLACK_SELECTORS as $selector) {
        expect($crawler->filter($selector)->count())->toBe(1);
    }
});

it('hides Slack on the profile page when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $admin = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $crawler = $client->request('GET', '/app/user/profile');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($crawler->filter('[data-controller="slack-config"]')->count())->toBe(0)
            ->and($crawler->filter('#slackConfigModal')->count())->toBe(0)
            ->and($crawler->filter('.connected-service-row')->count())->toBe(1);
    });
});

it('shows Slack on the profile page by default', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $admin = static::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client->loginUser($admin);

    $crawler = $client->request('GET', '/app/user/profile');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('[data-controller="slack-config"]')->count())->toBe(1)
        ->and($crawler->filter('#slackConfigModal')->count())->toBe(1)
        ->and($crawler->filter('.connected-service-row')->count())->toBe(2);
});

it('hides the Slack status in the topbar when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $admin = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $crawler = $client->request('GET', '/app/dashboard');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($crawler->filter('.avatar-dropdown-status')->count())->toBe(0);
    });
});

it('shows the Slack status in the topbar by default', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $admin = static::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client->loginUser($admin);

    $crawler = $client->request('GET', '/app/dashboard');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('.avatar-dropdown-status')->count())->toBe(1);
});

it('shows the Slack card on the dashboard by default', function (): void {
    static::ensureKernelShutdown();
    $entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $admin = $entityManager->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $slackMemberId = 'U-TEST-SLACK-DISABLED';
    $slackIntegration = $admin->slackIntegration;
    $createdIntegration = null === $slackIntegration;

    if ($createdIntegration) {
        $slackIntegration = new UserSlackIntegration($admin, $slackMemberId);
        $admin->slackIntegration = $slackIntegration;
        $entityManager->persist($slackIntegration);
        $entityManager->flush();
    }

    try {
        $client = static::createClient();
        $client->loginUser($admin);
        $crawler = $client->request('GET', '/app/dashboard');
        $slackTitle = static::getContainer()->get('translator')->trans('dashboard.title.slack', domain: 'admin');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($crawler->filter('.card-title')->each(fn ($node): string => $node->text()))
            ->toContain($slackTitle);
    } finally {
        if ($createdIntegration) {
            $cleanupEntityManager = static::getContainer()->get(EntityManagerInterface::class);
            $cleanupIntegration = $cleanupEntityManager->getRepository(UserSlackIntegration::class)
                ->findOneBy(['slackMemberId' => $slackMemberId]);
            $cleanupAdmin = $cleanupEntityManager->getRepository(User::class)->find($admin->id);

            if ($cleanupIntegration instanceof UserSlackIntegration) {
                $cleanupEntityManager->remove($cleanupIntegration);
            }
            if ($cleanupAdmin instanceof User) {
                $cleanupAdmin->slackIntegration = null;
            }
            $cleanupEntityManager->flush();
            expect($cleanupEntityManager->getRepository(UserSlackIntegration::class)
                ->findOneBy(['slackMemberId' => $slackMemberId]))->toBeNull();
        }
    }
});

it('hides the Slack card on the dashboard when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $admin = $entityManager->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $slackMemberId = 'U-TEST-SLACK-DISABLED';
        $slackIntegration = $admin->slackIntegration;
        $createdIntegration = null === $slackIntegration;

        if ($createdIntegration) {
            $slackIntegration = new UserSlackIntegration($admin, $slackMemberId);
            $admin->slackIntegration = $slackIntegration;
            $entityManager->persist($slackIntegration);
            $entityManager->flush();
        }

        try {
            $client = static::createClient();
            $client->loginUser($admin);
            $crawler = $client->request('GET', '/app/dashboard');
            $slackTitle = static::getContainer()->get('translator')->trans('dashboard.title.slack', domain: 'admin');
            $cardTitles = $crawler->filter('.card-title')->each(fn ($node): string => $node->text());

            expect($client->getResponse()->getStatusCode())->toBe(200)
                ->and($cardTitles)->not->toBeEmpty()
                ->and($cardTitles)
                ->not->toContain($slackTitle);
        } finally {
            if ($createdIntegration) {
                $cleanupEntityManager = static::getContainer()->get(EntityManagerInterface::class);
                $cleanupIntegration = $cleanupEntityManager->getRepository(UserSlackIntegration::class)
                    ->findOneBy(['slackMemberId' => $slackMemberId]);
                $cleanupAdmin = $cleanupEntityManager->getRepository(User::class)->find($admin->id);

                if ($cleanupIntegration instanceof UserSlackIntegration) {
                    $cleanupEntityManager->remove($cleanupIntegration);
                }
                if ($cleanupAdmin instanceof User) {
                    $cleanupAdmin->slackIntegration = null;
                }
                $cleanupEntityManager->flush();
                expect($cleanupEntityManager->getRepository(UserSlackIntegration::class)
                    ->findOneBy(['slackMemberId' => $slackMemberId]))->toBeNull();
            }
        }
    });
});

it('uses neutral profile help text when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $admin = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $response = $client->request('GET', '/app/user/profile');
        $neutralHelp = static::getContainer()->get('translator')->trans(
            'crud.user_profile.field.birth_date_help_without_slack',
            domain: 'admin',
        );
        $neutralAnniversaryHelp = static::getContainer()->get('translator')->trans(
            'crud.user_profile.field.has_celebrate_work_anniversary_help_without_slack',
            domain: 'admin',
        );

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($response->text())->not->toContain('Slackbot')
            ->and($response->text())->toContain($neutralHelp)
            ->and($response->text())->toContain($neutralAnniversaryHelp);
    });
});

it('uses Slackbot profile help text by default', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $admin = static::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client->loginUser($admin);

    $response = $client->request('GET', '/app/user/profile');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($response->text())->toContain('Slackbot');
});

it('hides the Slack card on the integrations page when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $admin = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $crawler = $client->request('GET', '/app/settings/integrations');
        $translator = static::getContainer()->get('translator');
        $slackTitle = $translator->trans('settings.integrations.slack.title', domain: 'admin');
        $calendarTitle = $translator->trans('settings.integrations.calendar.title', domain: 'admin');
        $dateNagerTitle = $translator->trans('settings.integrations.date_nager.title', domain: 'admin');
        $cardTitles = $crawler->filter('.settings-card-title')->each(fn ($node): string => $node->text());

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($cardTitles)->not->toContain($slackTitle)
            ->and($cardTitles)->toContain($calendarTitle)
            ->and($cardTitles)->toContain($dateNagerTitle)
            ->and($crawler->filter('a[href*="/slack-status-sync/oauth/authorize"]')->count())->toBe(0)
            ->and($crawler->filter('form[action*="/slack-status-sync/revoke"]')->count())->toBe(0);
    });
});

it('shows the Slack card on the integrations page by default', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $admin = static::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client->loginUser($admin);

    $crawler = $client->request('GET', '/app/settings/integrations');
    $slackTitle = static::getContainer()->get('translator')
        ->trans('settings.integrations.slack.title', domain: 'admin');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('.settings-card-title')->each(fn ($node): string => $node->text()))
        ->toContain($slackTitle);
});

it('renders the integrations page with a stored admin token when Slack is disabled', function (): void {
    static::ensureKernelShutdown();
    $entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $tokenId = Uuid::uuid4();
    $token = new SlackAdminToken($tokenId, 'not-decryptable', 'U-TEST-TOKEN');
    $entityManager->persist($token);
    $entityManager->flush();

    try {
        EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
            static::ensureKernelShutdown();
            $client = static::createClient();
            $admin = static::getContainer()->get(EntityManagerInterface::class)
                ->getRepository(User::class)
                ->findOneBy(['email' => 'admin@whoisooo.app']);
            $client->loginUser($admin);

            $crawler = $client->request('GET', '/app/settings/integrations');
            $translator = static::getContainer()->get('translator');
            $calendarTitle = $translator->trans('settings.integrations.calendar.title', domain: 'admin');
            $dateNagerTitle = $translator->trans('settings.integrations.date_nager.title', domain: 'admin');
            $cardTitles = $crawler->filter('.settings-card-title')->each(fn ($node): string => $node->text());

            expect($client->getResponse()->getStatusCode())->toBe(200)
                ->and($cardTitles)->toContain($calendarTitle)
                ->and($cardTitles)->toContain($dateNagerTitle);
        });
    } finally {
        $cleanupEntityManager = static::getContainer()->get(EntityManagerInterface::class);
        $cleanupToken = $cleanupEntityManager->find(SlackAdminToken::class, $tokenId);

        if ($cleanupToken instanceof SlackAdminToken) {
            $cleanupEntityManager->remove($cleanupToken);
        }
        $cleanupEntityManager->flush();
        expect($cleanupEntityManager->find(SlackAdminToken::class, $tokenId))->toBeNull();
    }
});
