<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Settings\SettingsFacade;
use App\Module\Settings\UseCase\Command\UpdateAppSettingsValueCommandHandler;
use App\Module\Settings\UseCase\Query\GetAllAppSettingsQueryHandler;
use App\Module\Settings\UseCase\Query\GetAppSettingsValueQueryHandler;
use App\Shared\Facade\AppSettingsFacadeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

function mcpAccessOff(): void
{
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->allows('isMcpEnabled')->andReturn(false);
    testContainer()->set(AppSettingsFacadeInterface::class, $settings);
}

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
});

it('returns not found for every MCP and OAuth endpoint when access is disabled', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    mcpAccessOff();
    $token = mintMcpAccessToken('admin@whoisooo.app');

    foreach ([
        ['GET', '/mcp'],
        ['PUT', '/mcp'],
        ['GET', '/oauth/authorize'],
        ['GET', '/oauth/token'],
        ['GET', '/oauth/revoke'],
        ['GET', '/.well-known/oauth-authorization-server'],
        ['GET', '/.well-known/oauth-protected-resource'],
        ['GET', '/.well-known/oauth-protected-resource/mcp'],
    ] as [$method, $path]) {
        $client->request($method, $path);

        expect($client->getResponse()->getStatusCode())->toBe(404)
            ->and($client->getResponse()->headers->has('Allow'))->toBeFalse()
            ->and($client->getResponse()->headers->has('WWW-Authenticate'))->toBeFalse();
    }

    $client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

    expect($client->getResponse()->getStatusCode())->toBe(404)
        ->and($client->getResponse()->headers->has('WWW-Authenticate'))->toBeFalse();
});

it('returns not found for the removed dynamic registration endpoint regardless of MCP access', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    foreach (['POST', 'OPTIONS'] as $method) {
        $client->request($method, '/oauth/register');
        expect($client->getResponse()->getStatusCode())->toBe(404);
    }

    self::ensureKernelShutdown();
    self::bootKernel();
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    mcpAccessOff();
    foreach (['POST', 'OPTIONS'] as $method) {
        $client->request($method, '/oauth/register');
        expect($client->getResponse()->getStatusCode())->toBe(404);
    }
});

it('keeps method-not-allowed responses when access is enabled', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();

    foreach ([['GET', '/oauth/token'], ['PUT', '/mcp']] as [$method, $path]) {
        $client->request($method, $path);

        expect($client->getResponse()->getStatusCode())->toBe(405)
            ->and($client->getResponse()->headers->has('Allow'))->toBeTrue();
    }
});

it('shows the disabled state and preserves existing grants in connected apps', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    mintMcpAccessToken('admin@whoisooo.app');

    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    mcpAccessOff();
    $client->loginUser($admin);
    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->toContain('Connected apps have been turned off by your administrator.')
        ->and($client->getResponse()->getContent())->toContain('MCP test client');
});

it('does not advertise the MCP URL in the empty connected apps state when access is disabled', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    foreach (['oauth_access_token', 'oauth_refresh_token', 'oauth_authorization_code', 'oauth_grant', 'oauth_client'] as $table) {
        $connection->executeStatement('DELETE FROM '.$table);
    }
    $admin = self::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    mcpAccessOff();
    $client->loginUser($admin);
    $client->request('GET', '/app/settings/connected-apps');

    expect($client->getResponse()->getContent())->toContain('Connected apps have been turned off by your administrator.')
        ->and($client->getResponse()->getContent())->not->toContain('https://whoisooo.test/mcp');
});

it('shows the MCP checkbox on the admin settings page', function (): void {
    $admin = self::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'admin@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($admin);
    $client->request('GET', '/app/settings');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->toContain('app_settings_form[mcpEnabled]');
});

it('forbids non-admins from changing MCP access', function (): void {
    $user = self::getContainer()->get(EntityManagerInterface::class)
        ->getRepository(User::class)
        ->findOneBy(['email' => 'user@whoisooo.app']);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->loginUser($user);
    $client->request('GET', '/app/settings');

    expect($client->getResponse()->getStatusCode())->toBe(403);
});

it('enables and disables MCP access through the admin settings form', function (): void {
    $settingsFile = dirname(__DIR__, 4).'/tests/_fixtures/files/app_setting.test.yaml';
    $before = file_get_contents($settingsFile);
    $tempFile = tempnam(sys_get_temp_dir(), 'app-settings-');
    copy(dirname(__DIR__, 4).'/src/Module/Settings/Config/app_setting.yaml', $tempFile);

    try {
        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        $client->disableReboot();
        $container = static::getContainer();
        $container->set(GetAllAppSettingsQueryHandler::class, new GetAllAppSettingsQueryHandler($tempFile));
        $container->set(GetAppSettingsValueQueryHandler::class, new GetAppSettingsValueQueryHandler($tempFile));
        $container->set(UpdateAppSettingsValueCommandHandler::class, new UpdateAppSettingsValueCommandHandler($tempFile, new Filesystem()));
        $container->set(AppSettingsFacadeInterface::class, new SettingsFacade(
            $container->get(GetAppSettingsValueQueryHandler::class),
            $container->get(GetAllAppSettingsQueryHandler::class),
            $container->get(UpdateAppSettingsValueCommandHandler::class),
        ));
        $admin = $container->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $crawler = $client->request('GET', '/app/settings');
        $form = $crawler->selectButton('Save Changes')->form();
        $form['app_settings_form[mcpEnabled]']->tick();
        $client->submit($form);
        expect(Yaml::parseFile($tempFile)['mcp']['enabled'])->toBeTrue();
        $client->request('GET', '/.well-known/oauth-authorization-server');
        expect($client->getResponse()->getStatusCode())->toBe(200);

        $crawler = $client->request('GET', '/app/settings');
        $form = $crawler->selectButton('Save Changes')->form();
        $form['app_settings_form[mcpEnabled]']->untick();
        $client->submit($form);
        expect(Yaml::parseFile($tempFile)['mcp']['enabled'])->toBeFalse();
        $client->request('GET', '/.well-known/oauth-authorization-server');
        expect($client->getResponse()->getStatusCode())->toBe(404);
    } finally {
        unlink($tempFile);
        expect(file_get_contents($settingsFile))->toBe($before);
    }
});
