<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Settings\SettingsFacade;
use App\Module\Settings\UseCase\Command\UpdateAppSettingsValueCommandHandler;
use App\Module\Settings\UseCase\Query\GetAllAppSettingsQueryHandler;
use App\Module\Settings\UseCase\Query\GetAppSettingsValueQueryHandler;
use App\Shared\Facade\AppSettingsFacadeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

it('renders the weekly digest schedule settings for an admin', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    $client->request('GET', '/app/settings');
    $crawler = $client->getCrawler();

    expect($crawler->text())
        ->toContain('Weekly Digest Schedule')
        ->toContain('Send day')
        ->toContain('Send time')
        ->toContain('Timezone');

    expect($crawler->filter('select[name="app_settings_form[weeklyDigestDay]"]')->count())->toBe(1)
        ->and($crawler->filter('select[name="app_settings_form[weeklyDigestTimezone]"]')->count())->toBe(1);
});

it('opens and saves the page with an unknown digest day', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'app-settings-');
    $settings = Yaml::parseFile(dirname(__DIR__, 4).'/_fixtures/files/app_setting.test.yaml');
    $settings['slack']['weekly_digest_day'] = 'FUNDAY';
    file_put_contents($file, Yaml::dump($settings));

    try {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        $container->set(AppSettingsFacadeInterface::class, new SettingsFacade(
            new GetAppSettingsValueQueryHandler($file),
            new GetAllAppSettingsQueryHandler($file),
            new UpdateAppSettingsValueCommandHandler($file, new Filesystem()),
        ));
        $client->loginUser($container->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']));

        $crawler = $client->request('GET', '/app/settings');

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($crawler->filter('select[name="app_settings_form[weeklyDigestDay]"] option[selected]')->attr('value'))->toBe('MON');

        $client->submit($crawler->selectButton('Save Changes')->form());

        expect(Yaml::parseFile($file)['slack']['weekly_digest_day'])->toBe('MON');
    } finally {
        unlink($file);
    }
});
