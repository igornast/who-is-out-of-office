<?php

declare(strict_types=1);

use OTPHP\TOTP;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

const TWO_FACTOR_USER_EMAIL = 'kwame.mensah@whoisooo.app';

beforeEach(function (): void {
    testContainer()->get('limiter.two_factor_login')->create(TWO_FACTOR_USER_EMAIL)->reset();
    static::ensureKernelShutdown();
});

afterEach(function (): void {
    Clock::set(new NativeClock());
    static::getContainer()->get('limiter.two_factor_login')->create(TWO_FACTOR_USER_EMAIL)->reset();
    static::getContainer()
        ->get('doctrine')
        ->getConnection()
        ->executeStatement(
            'UPDATE user SET is_two_factor_enabled = 0, totp_secret = NULL WHERE email = ?',
            [TWO_FACTOR_USER_EMAIL],
        );
});

function submitLoginForm($client): void
{
    $crawler = $client->request('GET', '/login');
    $form = $crawler->selectButton('Sign in')->form([
        '_username' => TWO_FACTOR_USER_EMAIL,
        '_password' => '123',
    ]);
    $client->submit($form);
}

function submitFirstFactor($client): void
{
    submitLoginForm($client);
    $client->followRedirect();
    $client->followRedirect();
}

function submitWrongTwoFactorCode($client): void
{
    $crawler = $client->request('GET', '/2fa');
    $client->submit($crawler->selectButton('Verify')->form(['_auth_code' => '000000']));
}

function submitCorrectTwoFactorCode($client, string $secret): void
{
    $crawler = $client->request('GET', '/2fa');
    while (time() % 30 > 24) {
        usleep(100_000);
    }
    $code = TOTP::createFromSecret($secret, new NativeClock())->now();
    $client->submit($crawler->selectButton('Verify')->form(['_auth_code' => $code]));
}

function lastAuthenticationError($client): ?Throwable
{
    return $client->getRequest()->getSession()->get(SecurityRequestAttributes::AUTHENTICATION_ERROR);
}

function signInPageMessages($client): array
{
    return $client->getCrawler()->filter('.alert-error, .alert-notice')->each(static fn ($message): string => $message->text());
}

function twoFactorExpiredNotice(): string
{
    $timeLimit = testContainer()->get('scheb_two_factor.firewall_context')->getFirewallConfig('main')->getTimeLimit();

    return sprintf('Your sign-in took longer than %d minutes. Please sign in again.', $timeLimit / 60);
}

it('completes form login, TOTP check and reaches the dashboard', function (): void {
    $client = static::createClient();
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);

    submitFirstFactor($client);

    expect($client->getRequest()->getPathInfo())->toBe('/2fa');

    $client->request('GET', '/app/dashboard');
    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/2fa');

    $crawler = $client->request('GET', '/2fa');
    $form = $crawler->selectButton('Verify')->form(['_auth_code' => TOTP::createFromSecret($secret, new NativeClock())->now()]);
    $client->submit($form);

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/app/dashboard');

    $client->request('GET', '/app/dashboard');
    expect($client->getResponse()->getStatusCode())->toBe(200);
});

it('keeps the decrypted TOTP secret out of the session right after the first factor login', function (): void {
    $client = static::createClient();
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);

    submitLoginForm($client);

    $stored = serialize($client->getRequest()->getSession()->all());

    expect($stored)->toContain('_security_main')
        ->and($stored)->not->toContain($secret);
});

it('rejects a wrong TOTP code', function (): void {
    $client = static::createClient();
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, 'JBSWY3DPEHPK3PXP');

    submitFirstFactor($client);
    $crawler = $client->request('GET', '/2fa');
    $form = $crawler->selectButton('Verify')->form(['_auth_code' => '000000']);
    $client->submit($form);
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/2fa');
});

it('keeps the 2FA code limit after a new password sign-in', function (): void {
    $client = static::createClient([], ['REMOTE_ADDR' => uniqueTestIp()]);
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);
    submitFirstFactor($client);

    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        submitWrongTwoFactorCode($client);

        expect(lastAuthenticationError($client))->toBeInstanceOf(InvalidTwoFactorCodeException::class);
    }

    $client->restart();
    $client->setServerParameter('REMOTE_ADDR', uniqueTestIp());
    submitFirstFactor($client);

    expect($client->getRequest()->getPathInfo())->toBe('/2fa');

    submitCorrectTwoFactorCode($client, $secret);

    expect($client->getResponse()->headers->get('Location'))->toContain('/2fa')
        ->and(lastAuthenticationError($client))->toBeInstanceOf(TooManyLoginAttemptsAuthenticationException::class);

    $client->request('GET', '/app/dashboard');

    expect($client->getResponse()->headers->get('Location'))->toContain('/2fa');
});

it('resets the 2FA code limit after a correct code', function (): void {
    $client = static::createClient();
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);

    for ($signIn = 1; $signIn <= 2; ++$signIn) {
        $client->restart();
        $client->setServerParameter('REMOTE_ADDR', uniqueTestIp());
        submitFirstFactor($client);

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            submitWrongTwoFactorCode($client);

            expect(lastAuthenticationError($client))->toBeInstanceOf(InvalidTwoFactorCodeException::class);
        }

        submitCorrectTwoFactorCode($client, $secret);

        expect($client->getResponse()->headers->get('Location'))->toContain('/app/dashboard');
    }
});

it('accepts a correct code until the 2 minutes for the 2FA step are over', function (): void {
    $clock = new MockClock();
    Clock::set($clock);
    $client = static::createClient();
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);
    submitFirstFactor($client);

    $clock->sleep(119);
    $code = TOTP::createFromSecret($secret, $clock)->now();
    $client->submit($client->getCrawler()->selectButton('Verify')->form(['_auth_code' => $code]));

    expect($client->getResponse()->headers->get('Location'))->toContain('/app/dashboard');
});

it('asks for a new sign-in when the 2 minutes for the 2FA step are over', function (): void {
    $clock = new MockClock();
    Clock::set($clock);
    $client = static::createClient();
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);
    submitFirstFactor($client);

    $clock->sleep(120);
    $code = TOTP::createFromSecret($secret, $clock)->now();
    $client->submit($client->getCrawler()->selectButton('Verify')->form(['_auth_code' => $code]));

    expect($client->getResponse()->headers->get('Location'))->toEndWith('/login');

    $client->request('GET', '/app/dashboard');

    expect($client->getResponse()->headers->get('Location'))->toEndWith('/login');

    submitFirstFactor($client);
    $client->submit($client->getCrawler()->selectButton('Verify')->form(['_auth_code' => $code]));

    expect($client->getResponse()->headers->get('Location'))->toContain('/app/dashboard');
});

it('tells the user on the sign-in page that the 2 minutes for the 2FA step are over', function (Closure $nextStep): void {
    $clock = new MockClock();
    Clock::set($clock);
    $client = static::createClient();
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, 'JBSWY3DPEHPK3PXP');
    submitFirstFactor($client);

    $clock->sleep(120);
    $nextStep($client);
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and(signInPageMessages($client))->toBe([twoFactorExpiredNotice()]);

    $client->request('GET', '/login');

    expect(signInPageMessages($client))->toBe([]);
})->with([
    'submitting a code' => [fn (KernelBrowser $client) => $client->submitForm('Verify', ['_auth_code' => '000000'])],
    'reloading the code page' => [fn (KernelBrowser $client) => $client->request('GET', '/2fa')],
    'opening an app page' => [fn (KernelBrowser $client) => $client->request('GET', '/app/dashboard')],
]);

it('shows only the notice when a wrong code was refused just before the 2 minutes are over', function (): void {
    $clock = new MockClock();
    Clock::set($clock);
    $client = static::createClient();
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, 'JBSWY3DPEHPK3PXP');
    submitFirstFactor($client);

    $clock->sleep(119);
    $client->submitForm('Verify', ['_auth_code' => '000000']);

    expect($client->getResponse()->headers->get('Location'))->toEndWith('/2fa');

    $clock->sleep(1);
    $client->followRedirect();
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and(signInPageMessages($client))->toBe([twoFactorExpiredNotice()]);
});

it('shows no notice after a sign-in in time and a sign-out', function (): void {
    $client = static::createClient();
    $secret = 'JBSWY3DPEHPK3PXP';
    enableTwoFactorFor(static::getContainer(), TWO_FACTOR_USER_EMAIL, $secret);
    submitFirstFactor($client);
    submitCorrectTwoFactorCode($client, $secret);

    expect($client->getResponse()->headers->get('Location'))->toContain('/app/dashboard')
        ->and($client->getRequest()->getSession()->getFlashBag()->peekAll())->toBe([]);

    $client->request('GET', '/logout');
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and(signInPageMessages($client))->toBe([]);
});
