<?php

declare(strict_types=1);

use App\Tests\_fixtures\EnvOverride;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

it('sends no Slack message from the weekly digest when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $application = new Application(static::bootKernel());
        $application->setAutoExit(false);

        $tester = new CommandTester($application->find('slack:weekly_digest'));
        $tester->execute([]);

        expect($tester->getStatusCode())->toBe(Command::SUCCESS)
            ->and(static::getNotifierEvents())->toBeEmpty();
    });
});

it('sends the weekly digest when Slack is enabled', function (): void {
    static::ensureKernelShutdown();
    $application = new Application(static::bootKernel());
    $application->setAutoExit(false);

    $tester = new CommandTester($application->find('slack:weekly_digest'));
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS)
        ->and(static::getNotifierEvents())->not->toBeEmpty();
});
