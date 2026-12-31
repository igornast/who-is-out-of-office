<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Settings\SettingsFacade;
use App\Module\Settings\UseCase\Command\UpdateAppSettingsValueCommandHandler;
use App\Module\Settings\UseCase\Query\GetAllAppSettingsQueryHandler;
use App\Module\Settings\UseCase\Query\GetAppSettingsValueQueryHandler;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Tests\_fixtures\EnvOverride;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

const SLACK_REQUEST_MODE_SETTINGS_SELECT = 'select[name="app_settings_form[slackRequestMode]"]';

function slackRequestModeSettingsFile(?string $storedMode = null): string
{
    $settings = Yaml::parseFile(dirname(__DIR__, 4).'/_fixtures/files/app_setting.test.yaml');

    if (null !== $storedMode) {
        $settings['slack']['request_mode'] = $storedMode;
    }

    $file = tempnam(sys_get_temp_dir(), 'app-settings-');
    file_put_contents($file, Yaml::dump($settings));

    return $file;
}

function slackRequestModeSettingsStored(string $file): array
{
    return Yaml::parseFile($file);
}

function slackRequestModeSettingsLogin(KernelBrowser $client, Container $container, string $file): void
{
    $client->disableReboot();
    $container->set(AppSettingsFacadeInterface::class, new SettingsFacade(
        new GetAppSettingsValueQueryHandler($file),
        new GetAllAppSettingsQueryHandler($file),
        new UpdateAppSettingsValueCommandHandler($file, new Filesystem()),
    ));
    $client->loginUser(
        $container->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']),
    );
}

it('shows the Slack request mode in the Slack Integration card', function (): void {
    $file = slackRequestModeSettingsFile();

    try {
        $client = static::createClient();
        slackRequestModeSettingsLogin($client, static::getContainer(), $file);

        $crawler = $client->request('GET', '/app/settings');
        $slackCard = $crawler->filterXPath('//div[contains(concat(" ", normalize-space(@class), " "), " settings-card ")][.//h3[normalize-space()="Slack Integration"]]');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($slackCard->count())->toBe(1)
            ->and($slackCard->filter(SLACK_REQUEST_MODE_SETTINGS_SELECT)->count())->toBe(1);
    } finally {
        unlink($file);
    }
});

it('saves the chosen Slack request mode', function (): void {
    $file = slackRequestModeSettingsFile();

    try {
        $client = static::createClient();
        slackRequestModeSettingsLogin($client, static::getContainer(), $file);

        $crawler = $client->request('GET', '/app/settings');

        expect(slackRequestModeSettingsStored($file)['slack'])->not->toHaveKey('request_mode')
            ->and($crawler->filter(SLACK_REQUEST_MODE_SETTINGS_SELECT.' option[selected]')->attr('value'))->toBe('interactive');

        $form = $crawler->selectButton('Save Changes')->form();
        $form['app_settings_form[slackRequestMode]']->select('informational');
        $client->submit($form);

        expect(slackRequestModeSettingsStored($file)['slack']['request_mode'])->toBe('informational');

        $crawler = $client->request('GET', '/app/settings');

        expect($crawler->filter(SLACK_REQUEST_MODE_SETTINGS_SELECT.' option[selected]')->attr('value'))->toBe('informational');
    } finally {
        unlink($file);
    }
});

it('opens and saves the page with an unknown Slack request mode', function (): void {
    $file = slackRequestModeSettingsFile('buttons');

    try {
        $client = static::createClient();
        slackRequestModeSettingsLogin($client, static::getContainer(), $file);

        $crawler = $client->request('GET', '/app/settings');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($crawler->filter(SLACK_REQUEST_MODE_SETTINGS_SELECT.' option[selected]')->attr('value'))->toBe('interactive');

        $client->submit($crawler->selectButton('Save Changes')->form());

        expect(slackRequestModeSettingsStored($file)['slack']['request_mode'])->toBe('interactive');
    } finally {
        unlink($file);
    }
});

it('keeps the stored Slack request mode when Slack is disabled', function (): void {
    $file = slackRequestModeSettingsFile('informational');

    try {
        EnvOverride::run('SLACK_ENABLED', 'false', function () use ($file): void {
            static::ensureKernelShutdown();
            $client = static::createClient();
            slackRequestModeSettingsLogin($client, static::getContainer(), $file);

            $crawler = $client->request('GET', '/app/settings');

            expect($client->getResponse()->getStatusCode())->toBe(200)
                ->and($crawler->filter(SLACK_REQUEST_MODE_SETTINGS_SELECT)->count())->toBe(0);

            $form = $crawler->selectButton('Save Changes')->form();
            $form['app_settings_form[organizationName]'] = 'Updated Organization';
            $client->submit($form);

            expect(slackRequestModeSettingsStored($file)['organization']['name'])->toBe('Updated Organization')
                ->and(slackRequestModeSettingsStored($file)['slack']['request_mode'])->toBe('informational');
        });
    } finally {
        unlink($file);
    }
});
