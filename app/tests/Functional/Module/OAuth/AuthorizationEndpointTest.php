<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Settings\SettingsFacade;
use App\Module\Settings\UseCase\Command\UpdateAppSettingsValueCommandHandler;
use App\Module\Settings\UseCase\Query\GetAllAppSettingsQueryHandler;
use App\Module\Settings\UseCase\Query\GetAppSettingsValueQueryHandler;
use App\Shared\Facade\AppSettingsFacadeInterface;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

const AUTHORIZATION_TEST_USER = 'admin@whoisooo.app';

function emulateBrowserDoubleSubmit(KernelBrowser $client, Form $form): void
{
    $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $form->setValues(['o_auth_consent_form[_token]' => $token]);
    $client->getCookieJar()->set(new Cookie('__Host-csrf-token_'.$token, 'csrf-token', path: '/', secure: true));
}

beforeEach(function (): void {
    self::bootKernel();
    self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM oauth_authorization_code');
    self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM oauth_grant');
    self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM oauth_client');
    $this->oauthClient = (object) ['clientId' => 'whoisooo-test-client', 'clientName' => 'Test MCP client'];
    $userId = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM user WHERE email = ?', [AUTHORIZATION_TEST_USER]);
    self::getContainer()->get('limiter.oauth_authorize_decision')->create((string) $userId)->reset();
    $this->authorizeQuery = [
        'response_type' => 'code',
        'client_id' => $this->oauthClient->clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'leave:read leave:write',
        'resource' => 'https://whoisooo.test/mcp',
        'state' => 'test-state',
    ];
});

afterEach(function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $connection->executeStatement('DELETE FROM invitation WHERE token = ?', ['oauth-task6-pending']);
    $connection->executeStatement('UPDATE user SET is_active = 1 WHERE email = ?', [AUTHORIZATION_TEST_USER]);
    $connection->executeStatement('UPDATE user SET is_two_factor_enabled = 0, totp_secret = NULL WHERE email = ?', ['kwame.mensah@whoisooo.app']);
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
});

it('sends an anonymous user to login and back to the consent page', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/login');

    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toStartWith('https://whoisooo.test/oauth/authorize?')
        ->and($client->getResponse()->headers->get('Location'))->toContain('client_id='.$this->authorizeQuery['client_id']);

    $client->followRedirect();

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->getContent())->toContain('Test MCP client')
        ->and($client->getResponse()->getContent())->toContain('(added by your administrator)')
        ->and($client->getResponse()->getContent())->not->toContain('Access will be sent to an application on this computer.')
        ->and($client->getResponse()->getContent())->toContain('This application is asking to connect to your account at Your Organization.');
});

it('uses the configured organization name on the consent page', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    $settingsFile = dirname(__DIR__, 4).'/tests/_fixtures/files/app_setting.test.yaml';
    $tempFile = null;
    try {
        $tempFile = tempnam(sys_get_temp_dir(), 'oauth-settings-');
        if (!is_string($tempFile)) {
            throw new RuntimeException('Unable to create temporary settings file.');
        }
        copy($settingsFile, $tempFile);
        $settings = Yaml::parseFile($tempFile);
        $settings['organization']['name'] = 'Acme Ltd';
        file_put_contents($tempFile, Yaml::dump($settings));

        $container = self::getContainer();
        $container->set(AppSettingsFacadeInterface::class, new SettingsFacade(
            new GetAppSettingsValueQueryHandler($tempFile),
            new GetAllAppSettingsQueryHandler($tempFile),
            new UpdateAppSettingsValueCommandHandler($tempFile, new Filesystem()),
        ));

        $user = $container->get('doctrine')->getRepository(User::class)->findOneBy(['email' => AUTHORIZATION_TEST_USER]);
        $client->loginUser($user);
        $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));

        expect($client->getResponse()->getStatusCode())->toBe(200)
            ->and($client->getResponse()->getContent())->toContain('This application is asking to connect to your account at Acme Ltd.');
    } finally {
        if (is_string($tempFile) && file_exists($tempFile)) {
            unlink($tempFile);
        }
    }
});

it('returns a normal protected-page login to the dashboard', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/app/balance-history');
    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/login');

    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toEndWith('/app/dashboard');
});

it('returns a 2FA user to the consent page after the code check', function (): void {
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), 'kwame.mensah@whoisooo.app', $secret);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $client->request('GET', '/login');
    $form = $client->getCrawler()->selectButton('Sign in')->form([
        '_username' => 'kwame.mensah@whoisooo.app',
        '_password' => '123',
    ]);
    $client->submit($form);
    $client->followRedirect();
    $client->followRedirect();
    $crawler = $client->request('GET', '/2fa');
    $form = $crawler->selectButton('Verify')->form([
        '_auth_code' => TOTP::createFromSecret($secret, new NativeClock())->now(),
    ]);
    $client->submit($form);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/oauth/authorize');
});

it('keeps a session between password and TOTP away from GET and POST /oauth/authorize', function (): void {
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), 'kwame.mensah@whoisooo.app', $secret);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $client->request('GET', '/login');
    $form = $client->getCrawler()->selectButton('Sign in')->form([
        '_username' => 'kwame.mensah@whoisooo.app',
        '_password' => '123',
    ]);
    $client->submit($form);
    $client->followRedirect();
    $client->followRedirect();

    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/2fa');

    $client->request('POST', '/oauth/authorize', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'], parameters: []);
    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/2fa')
        ->and($client->getResponse()->getContent())->not->toContain('Test MCP client')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
});

it('renders an error page and does not redirect for an unknown client', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $query = $this->authorizeQuery;
    $query['client_id'] = 'unknown-client';
    $client->request('GET', '/oauth/authorize?'.http_build_query($query));

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and($client->getResponse()->isRedirect())->toBeFalse()
        ->and($client->getResponse()->getContent())->toContain('Unknown application')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_client WHERE client_id = ?', ['unknown-client']))->toBe(0);
});

it('returns a 503 error page without redirect when the OAuth server is misconfigured', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    $adminEntity = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => AUTHORIZATION_TEST_USER]);
    $client->loginUser($adminEntity);
    self::getContainer()->set(App\Module\OAuth\Service\OAuthServerConfig::class, new App\Module\OAuth\Service\OAuthServerConfig('http://localhost', 'prod'));
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));

    expect($client->getResponse()->getStatusCode())->toBe(503)
        ->and($client->getResponse()->isRedirect())->toBeFalse()
        ->and($client->getResponse()->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'")
        ->and($client->getResponse()->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($client->getResponse()->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('no-store')
        ->and($client->getResponse()->getContent())->toContain('Authorization unavailable');
});

it('renders an error page and does not redirect for an unregistered redirect URI', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $query = $this->authorizeQuery;
    $query['redirect_uri'] = 'https://evil.example/callback';
    $client->request('GET', '/oauth/authorize?'.http_build_query($query));

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and($client->getResponse()->headers->has('Location'))->toBeFalse();
});

it('renders the error page for array-valued parameters', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $query = $this->authorizeQuery;
    unset($query['client_id']);
    $client->request('GET', '/oauth/authorize?'.http_build_query($query).'&client_id%5B%5D=x');

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and($client->getResponse()->isRedirect())->toBeFalse();
});

it('redirects with invalid_request when PKCE is missing', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $query = $this->authorizeQuery;
    unset($query['code_challenge']);
    $client->request('GET', '/oauth/authorize?'.http_build_query($query));

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('error=invalid_request')
        ->and($client->getResponse()->headers->get('Location'))->toContain('iss=https%3A%2F%2Fwhoisooo.test');
});

it('sends anti-framing and same-origin referrer headers on the consent and error pages', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    expect($client->getResponse()->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'")
        ->and($client->getResponse()->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($client->getResponse()->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('no-store');

    $query = $this->authorizeQuery;
    $query['client_id'] = 'unknown-client';
    $client->request('GET', '/oauth/authorize?'.http_build_query($query));

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and($client->getResponse()->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'")
        ->and($client->getResponse()->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($client->getResponse()->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('no-store');
});

it('rejects a browser consent POST with null Origin and no Referer after origin CSRF history', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    emulateBrowserDoubleSubmit($client, $form);
    $client->getHistory()->clear();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'null']);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
});

it('accepts a browser consent POST with null Origin when the session has no origin CSRF history', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => AUTHORIZATION_TEST_USER]);
    $client->loginUser($user);
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    emulateBrowserDoubleSubmit($client, $form);
    $client->getHistory()->clear();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'null']);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toStartWith($this->authorizeQuery['redirect_uri'].'?')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(1);
});

it('issues a code bound to state and iss on approve', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $before = new DateTimeImmutable();
    $client->getHistory()->clear();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);

    $location = $client->getResponse()->headers->get('Location');

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($location)->toStartWith($this->authorizeQuery['redirect_uri'].'?')
        ->and($location)->toContain('state=test-state')
        ->and($location)->toContain('iss=https%3A%2F%2Fwhoisooo.test');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $redirectParameters);
    $code = $redirectParameters['code'] ?? '';
    $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT code_hash, scopes, expires_at FROM oauth_authorization_code');
    expect($code)->toStartWith('ooo_ac_')
        ->and($row)->not->toBeFalse()
        ->and($row['code_hash'])->toBe(hash('sha256', $code))
        ->and(json_decode((string) $row['scopes'], true))->toBe(['leave:read', 'leave:write'])
        ->and(abs((new DateTimeImmutable((string) $row['expires_at']))->getTimestamp() - $before->modify('+60 seconds')->getTimestamp()))->toBeLessThanOrEqual(3);
    expect(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_client WHERE client_id = ?', [$this->oauthClient->clientId]))->toBe(1);
});

it('redirects with access_denied on deny', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Deny')->form();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('error=access_denied')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_client WHERE client_id = ?', [$this->oauthClient->clientId]))->toBe(0);
});

it('accepts a loopback redirect on another port', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $query = $this->authorizeQuery;
    $query['redirect_uri'] = 'http://localhost:9000/callback';
    $client->request('GET', '/oauth/authorize?'.http_build_query($query));

    expect($client->getResponse()->getContent())->toContain('Access will be sent to an application on this computer.');

    $form = $client->getCrawler()->selectButton('Allow')->form();
    $client->getHistory()->clear();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toStartWith($query['redirect_uri'].'?');
});

it('blocks an inactive user at login', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->request('GET', '/login');
    $form = $client->getCrawler()->selectButton('Sign in')->form([
        '_username' => 'deactivated@whoisooo.app',
        '_password' => '123',
    ]);
    $client->submit($form);
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toEndWith('/login')
        ->and($client->getResponse()->getContent())->not->toContain('Test MCP client');
});

it('refuses an already logged-in user who was then deactivated', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    self::getContainer()->get(Connection::class)->executeStatement('UPDATE user SET is_active = 0 WHERE email = ?', [AUTHORIZATION_TEST_USER]);
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toEndWith('/login')
        ->and($client->getResponse()->getContent())->not->toContain('Test MCP client');
});

it('refuses a logged-in user with a pending invitation', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $userId = $connection->fetchOne('SELECT id FROM user WHERE email = ?', [AUTHORIZATION_TEST_USER]);
    $connection->executeStatement('INSERT INTO invitation (id, token, user_id, created_at) VALUES (?, ?, ?, ?)', [
        Ramsey\Uuid\Uuid::uuid4()->toString(),
        'oauth-task6-pending',
        $userId,
        (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ]);
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));

    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and($client->getResponse()->getContent())->not->toContain('Test MCP client');
});

it('rejects a consent POST with an unknown or reused requestId', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->submit($form, ['o_auth_consent_form[requestId]' => 'unknown'], ['HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and($client->getResponse()->isRedirect())->toBeFalse();
});

it('rejects a consent POST with a foreign or empty Origin at the same-origin check', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'https://evil.example']);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);

    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->submit($form, [], ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => '']);
    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
});

it('rejects a consent POST with no Origin or Referer when the stateless CSRF cookie is missing', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => AUTHORIZATION_TEST_USER]);
    $client->loginUser($user);
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->getHistory()->clear();
    $token = str_repeat('d', 24);
    $client->submit($form, ['o_auth_consent_form[_token]' => $token], []);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
});

it('rejects a consent POST with a foreign Origin before CSRF validation', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $token = str_repeat('a', 24);
    $client->getCookieJar()->set(new Cookie('__Host-csrf-token_'.$token, 'csrf-token', path: '/', secure: true));
    $client->submit($form, ['o_auth_consent_form[_token]' => $token], ['HTTP_ORIGIN' => 'https://evil.example']);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
});

it('accepts a same-origin fetch POST when Origin is null', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->submit($form, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => '']);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toStartWith($this->authorizeQuery['redirect_uri'].'?')
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(1);
});

it('accepts a plain HTTP consent POST with a same-origin HTTP Origin', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    emulateBrowserDoubleSubmit($client, $form);
    $client->getHistory()->clear();
    $client->submit($form, [], ['HTTP_ORIGIN' => 'http://whoisooo.test']);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($location = $client->getResponse()->headers->get('Location'))->toStartWith($this->authorizeQuery['redirect_uri'].'?')
        ->and($location)->toContain('code=')
        ->and($location)->toContain('state=test-state');
});

it('rejects cross-site and same-site fetch POSTs even with a same-origin Origin', function (string $site): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->submit($form, [], ['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_ORIGIN' => 'https://whoisooo.test']);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
})->with(['cross-site', 'same-site']);

it('rejects same-origin fetch POSTs with a tampered or missing token', function (string $token): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $client->submit($form, ['o_auth_consent_form[_token]' => $token], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => '']);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(0);
})->with([
    'tampered' => 'tampered',
    'missing' => '',
]);

it('rejects a reused requestId after issuing only one code', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Allow')->form();
    $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => ''];
    $client->submit($form, [], $headers);
    expect($client->getResponse()->isRedirect())->toBeTrue();

    $client->submit($form, [], $headers);

    expect($client->getResponse()->getStatusCode())->toBe(400)
        ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM oauth_authorization_code'))->toBe(1);
});

it('rate limits consent decisions per user', function (): void {
    $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $client->disableReboot();
    loginWithBrowserKitForm($client, AUTHORIZATION_TEST_USER, '123');
    $crawler = $client->request('GET', '/oauth/authorize?'.http_build_query($this->authorizeQuery));
    $form = $crawler->selectButton('Deny')->form();
    $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => ''];

    for ($i = 1; $i <= 30; ++$i) {
        $client->submit($form, [], $headers);
    }
    $client->submit($form, [], $headers);

    expect($client->getResponse()->getStatusCode())->toBe(429)
        ->and($client->getResponse()->headers->has('Retry-After'))->toBeTrue()
        ->and($client->getResponse()->getContent())->toContain('Too many authorization decisions');
});
