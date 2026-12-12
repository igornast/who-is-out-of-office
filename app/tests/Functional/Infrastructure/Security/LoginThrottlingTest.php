<?php

declare(strict_types=1);

function waitPastLoginThrottleWindowStartSecond(int $second): void
{
    while (time() <= $second) {
        usleep(1000);
    }
}

it('refuses the sixth login attempt after five failed ones, even with the right password', function (): void {
    $client = static::createClient([], ['REMOTE_ADDR' => uniqueTestIp()]);
    $firstFailedAttemptSecond = 0;

    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        loginWithBrowserKitForm($client, 'user@whoisooo.app', 'wrong-password');
        if (1 === $attempt) {
            $firstFailedAttemptSecond = time();
        }
        $client->followRedirect();

        expect($client->getResponse()->getContent())->toContain('Invalid credentials.');
    }

    waitPastLoginThrottleWindowStartSecond($firstFailedAttemptSecond);
    loginWithBrowserKitForm($client, 'user@whoisooo.app', '123');
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and($client->getResponse()->getContent())->toContain('Too many failed sign-in attempts. Please try again in 15 minutes.');

    $client->request('GET', '/app/dashboard');

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/login');
});

it('resets the username and IP bucket after a successful sign-in', function (): void {
    $client = static::createClient([], ['REMOTE_ADDR' => uniqueTestIp()]);

    for ($attempt = 1; $attempt <= 4; ++$attempt) {
        loginWithBrowserKitForm($client, 'user@whoisooo.app', 'wrong-password');
        $client->followRedirect();

        expect($client->getResponse()->getContent())->toContain('Invalid credentials.');
    }

    loginWithBrowserKitForm($client, 'user@whoisooo.app', '123');
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/app/dashboard');

    $client->request('GET', '/logout');
    $client->followRedirect();

    $firstFailedAttemptSecond = 0;

    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        loginWithBrowserKitForm($client, 'user@whoisooo.app', 'wrong-password');
        if (1 === $attempt) {
            $firstFailedAttemptSecond = time();
        }
        $client->followRedirect();

        expect($client->getResponse()->getContent())
            ->toContain('Invalid credentials.')
            ->and($client->getResponse()->getContent())
            ->not->toContain('Too many failed sign-in attempts. Please try again in 15 minutes.');
    }

    waitPastLoginThrottleWindowStartSecond($firstFailedAttemptSecond);
    loginWithBrowserKitForm($client, 'user@whoisooo.app', '123');
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and($client->getResponse()->getContent())->toContain('Too many failed sign-in attempts. Please try again in 15 minutes.');
});

it('still lets the same user log in from another IP', function (): void {
    $client = static::createClient([], ['REMOTE_ADDR' => uniqueTestIp()]);
    $firstFailedAttemptSecond = 0;

    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        loginWithBrowserKitForm($client, 'user@whoisooo.app', 'wrong-password');
        if (1 === $attempt) {
            $firstFailedAttemptSecond = time();
        }
    }

    waitPastLoginThrottleWindowStartSecond($firstFailedAttemptSecond);
    loginWithBrowserKitForm($client, 'user@whoisooo.app', '123');
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and($client->getResponse()->getContent())->toContain('Too many failed sign-in attempts. Please try again in 15 minutes.');

    $client->setServerParameter('REMOTE_ADDR', uniqueTestIp());
    loginWithBrowserKitForm($client, 'user@whoisooo.app', '123');

    expect($client->getResponse()->isRedirect())->toBeTrue()
        ->and($client->getResponse()->headers->get('Location'))->toContain('/app/dashboard');
});
