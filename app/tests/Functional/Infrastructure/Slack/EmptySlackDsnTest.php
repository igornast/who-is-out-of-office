<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Slack\SlackFacade;
use App\Shared\Facade\SlackFacadeInterface;
use App\Tests\_fixtures\EnvOverride;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;

it('sends a chat message through the container chatter', function (?string $dsn): void {
    EnvOverride::run('SLACK_DSN', $dsn, function (): void {
        static::ensureKernelShutdown();
        static::bootKernel();

        static::getContainer()->get(ChatterInterface::class)->send(new ChatMessage('test'));

        static::assertNotificationCount(1);
        expect(static::getNotifierMessage()?->getSubject())->toBe('test');
    });
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'missing' => null,
]);

it('builds the Slack facade', function (?string $dsn): void {
    EnvOverride::run('SLACK_DSN', $dsn, function (): void {
        static::ensureKernelShutdown();
        static::bootKernel();

        expect(static::getContainer()->get(SlackFacadeInterface::class))
            ->toBeInstanceOf(SlackFacade::class);
    });
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'missing' => null,
]);

it('runs the Slack console commands', function (?string $dsn): void {
    EnvOverride::run('SLACK_DSN', $dsn, function (): void {
        static::ensureKernelShutdown();
        $application = new Application(static::bootKernel());
        $application->setAutoExit(false);

        foreach (['slack:weekly_digest', 'slack:sync-statuses'] as $name) {
            $tester = new CommandTester($application->find($name));
            $tester->execute([]);

            expect($tester->getStatusCode())->toBe(Command::SUCCESS);
        }
    });
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'missing' => null,
]);

it('rejects an unsigned interactive request instead of failing', function (?string $dsn): void {
    EnvOverride::run('SLACK_DSN', $dsn, function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('POST', '/api/slack/interactive-endpoint');

        expect($client->getResponse()->getStatusCode())->toBe(400);
    });
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'missing' => null,
]);

it('renders the integrations page and lists SLACK_DSN as missing', function (?string $dsn): void {
    EnvOverride::run('SLACK_SIGNING_SECRET', 'test-secret', function () use ($dsn): void {
        EnvOverride::run('SLACK_AR_APPROVE_CHANNEL_ID', 'C000APPROVE', function () use ($dsn): void {
            EnvOverride::run('SLACK_AR_HR_DIGEST_CHANNEL_ID', 'C000DIGEST', function () use ($dsn): void {
                EnvOverride::run('SLACK_DSN', $dsn, function (): void {
                    static::ensureKernelShutdown();
                    $client = static::createClient();
                    $admin = static::getContainer()->get('doctrine')->getRepository(User::class)
                        ->findOneBy(['email' => 'admin@whoisooo.app']);
                    $client->loginUser($admin);
                    $crawler = $client->request('GET', '/app/settings/integrations');
                    $missingVars = $crawler->filter('.settings-status-value code')->each(fn ($node) => $node->text());

                    expect($client->getResponse()->getStatusCode())->toBe(200)
                        ->and($missingVars)->toContain('SLACK_DSN')
                        ->and($missingVars)->not->toContain('SLACK_SIGNING_SECRET')
                        ->and($missingVars)->not->toContain('SLACK_AR_APPROVE_CHANNEL_ID')
                        ->and($missingVars)->not->toContain('SLACK_AR_HR_DIGEST_CHANNEL_ID');
                });
            });
        });
    });
})->with([
    'empty' => '',
    'whitespace' => '   ',
    'missing' => null,
]);
