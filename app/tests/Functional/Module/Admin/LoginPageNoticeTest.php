<?php

declare(strict_types=1);

it('sets no session cookie on a login page visit without a session', function (): void {
    $client = static::createClient();
    $client->request('GET', '/login');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->headers->getCookies())->toBe([]);
});

it('shows the invalid invitation notice without a session', function (): void {
    $client = static::createClient();
    $client->request('GET', '/login?notice=invalid_invitation');
    $notice = static::getContainer()->get('translator')->trans('invitation.invalid_link', domain: 'messages');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getCrawler()->filter('.alert-notice')->count())->toBe(1)
        ->and($client->getCrawler()->filter('.alert-notice')->text())->toBe($notice)
        ->and($client->getResponse()->headers->getCookies())->toBe([]);
});

dataset('unrecognisedLoginNoticeCases', [
    'empty' => ['notice='],
    'unknown' => ['notice=made-up-notice'],
    'markup' => ['notice=%3Cb%3Emade-up-notice%3C%2Fb%3E'],
    'translation key' => ['notice=invitation.invalid_link'],
    'array' => ['notice%5B%5D=invalid_invitation'],
]);

it('shows no notice for an unrecognised value', function (string $query): void {
    $client = static::createClient();
    $client->request('GET', sprintf('/login?%s', $query));

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getCrawler()->filter('.alert-notice')->count())->toBe(0)
        ->and($client->getResponse()->getContent())->not->toContain('made-up-notice');
})->with('unrecognisedLoginNoticeCases');

it('signs in from the notice page', function (): void {
    $client = static::createClient();
    $crawler = $client->request('GET', '/login?notice=invalid_invitation');
    $client->submit($crawler->selectButton('Sign in')->form([
        '_username' => 'user@whoisooo.app',
        '_password' => '123',
    ]));
    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/app/dashboard')
        ->and($client->getResponse()->getStatusCode())->toBe(200);
});

it('still shows a warning flash on the login page', function (): void {
    $client = static::createClient();
    $session = $client->getSession();
    $session->getFlashBag()->add('warning', 'Seeded warning');
    $session->save();
    $crawler = $client->request('GET', '/login');

    expect($crawler->filter('.alert-notice')->count())->toBe(1)
        ->and($crawler->filter('.alert-notice')->text())->toBe('Seeded warning');
});

dataset('loginNoticeThemeCases', [
    'light/teal' => ['light', 'teal'],
    'light/sage' => ['light', 'sage'],
    'light/sunset' => ['light', 'sunset'],
    'light/lavender' => ['light', 'lavender'],
    'dark/teal' => ['dark', 'teal'],
    'dark/sage' => ['dark', 'sage'],
    'dark/sunset' => ['dark', 'sunset'],
    'dark/lavender' => ['dark', 'lavender'],
]);

it('styles success and warning notices differently and readably', function (string $mode, string $palette): void {
    $client = createPantherClient();
    $client->request('GET', '/login');

    try {
        $client->executeScript(sprintf(
            "localStorage.setItem('whosooo-theme', '%s'); localStorage.setItem('whosooo-palette', '%s');",
            $mode,
            $palette,
        ));
        $client->request('GET', '/login');
        $client->waitFor('.login-card');

        $theme = $client->executeScript(
            "const root = document.documentElement; return {dark: root.classList.contains('dark'), palette: root.dataset.palette ?? null};"
        );

        expect($theme['dark'])->toBe('dark' === $mode)
            ->and($theme['palette'])->toBe('teal' === $palette ? null : $palette);

        $notices = $client->executeScript(<<<'JS'
            const luminance = (color) => color.match(/\d+/g).slice(0, 3)
                .map((channel) => channel / 255)
                .map((channel) => channel <= 0.03928 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4))
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);

            const read = (className) => {
                const notice = document.createElement('div');
                notice.className = className;
                document.querySelector('.login-card').prepend(notice);
                const style = getComputedStyle(notice);
                const background = style.backgroundColor;
                const border = style.borderTopColor;
                const luminances = [luminance(style.color), luminance(background)];
                notice.remove();

                return {background, border, ratio: (Math.max(...luminances) + 0.05) / (Math.min(...luminances) + 0.05)};
            };

            return {success: read('alert-confirmation'), warning: read('alert-notice')};
            JS);

        expect($notices['success']['background'])->not->toBe('rgba(0, 0, 0, 0)')
            ->and($notices['warning']['background'])->not->toBe('rgba(0, 0, 0, 0)')
            ->and($notices['success']['background'])->not->toBe($notices['warning']['background'])
            ->and($notices['success']['border'])->not->toBe($notices['warning']['border'])
            ->and($notices['success']['ratio'])->toBeGreaterThanOrEqual(4.5)
            ->and($notices['warning']['ratio'])->toBeGreaterThanOrEqual(4.5);
    } finally {
        $client->executeScript("localStorage.removeItem('whosooo-theme'); localStorage.removeItem('whosooo-palette');");
    }
})->with('loginNoticeThemeCases');
