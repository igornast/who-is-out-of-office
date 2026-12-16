<?php

declare(strict_types=1);

it('sets no session cookie on a login page visit without a session', function (): void {
    $client = static::createClient();
    $client->request('GET', '/login');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->headers->getCookies())->toBe([]);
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
