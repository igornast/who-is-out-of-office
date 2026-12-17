<?php

declare(strict_types=1);

dataset('resetLinkNoticeThemeCases', [
    'light/teal' => ['light', 'teal'],
    'light/sage' => ['light', 'sage'],
    'light/sunset' => ['light', 'sunset'],
    'light/lavender' => ['light', 'lavender'],
    'dark/teal' => ['dark', 'teal'],
    'dark/sage' => ['dark', 'sage'],
    'dark/sunset' => ['dark', 'sunset'],
    'dark/lavender' => ['dark', 'lavender'],
]);

it('styles the dead reset link notice readably in every theme', function (string $mode, string $palette): void {
    $client = createPantherClient();
    $client->request('GET', '/password-reset/request');

    try {
        $client->executeScript(sprintf(
            "localStorage.setItem('whosooo-theme', '%s'); localStorage.setItem('whosooo-palette', '%s');",
            $mode,
            $palette,
        ));
        $client->request('GET', sprintf('/password-reset/%s', str_repeat('a', 64)));
        $client->waitForVisibility('.invitation-card .alert-danger');

        $theme = $client->executeScript(
            "const root = document.documentElement; return {dark: root.classList.contains('dark'), palette: root.dataset.palette ?? null};"
        );

        expect($theme['dark'])->toBe('dark' === $mode)
            ->and($theme['palette'])->toBe('teal' === $palette ? null : $palette);

        $errorNotice = $client->executeScript(<<<'JS'
            const luminance = (color) => color.match(/\d+/g).slice(0, 3)
                .map((channel) => channel / 255)
                .map((channel) => channel <= 0.03928 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4))
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);

            const errorStyle = getComputedStyle(document.querySelector('.invitation-card .alert-danger'));
            const errorLuminances = [luminance(errorStyle.color), luminance(errorStyle.backgroundColor)];
            const errorRatio = (Math.max(...errorLuminances) + 0.05) / (Math.min(...errorLuminances) + 0.05);
            return {
                errorBackground: errorStyle.backgroundColor,
                errorBorder: errorStyle.borderTopColor,
                errorRatio,
            };
            JS);

        $client->executeScript("document.querySelector('#password_reset_request_email').value = 'nonexistent@example.com';");
        $client->getCrawler()->filter('button[type="submit"]')->click();
        $client->waitForVisibility('.invitation-card .alert-success');

        $successNotice = $client->executeScript(<<<'JS'
            const luminance = (color) => color.match(/\d+/g).slice(0, 3)
                .map((channel) => channel / 255)
                .map((channel) => channel <= 0.03928 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4))
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);

            const successStyle = getComputedStyle(document.querySelector('.invitation-card .alert-success'));
            const successLuminances = [luminance(successStyle.color), luminance(successStyle.backgroundColor)];

            return {
                successBackground: successStyle.backgroundColor,
                successBorder: successStyle.borderTopColor,
                successRatio: (Math.max(...successLuminances) + 0.05) / (Math.min(...successLuminances) + 0.05),
            };
            JS);

        expect($errorNotice['errorBackground'])->not->toBe('rgba(0, 0, 0, 0)')
            ->and($successNotice['successBackground'])->not->toBe('rgba(0, 0, 0, 0)')
            ->and($errorNotice['errorBackground'])->not->toBe($successNotice['successBackground'])
            ->and($errorNotice['errorBorder'])->not->toBe($successNotice['successBorder'])
            ->and($errorNotice['errorRatio'])->toBeGreaterThanOrEqual(4.5)
            ->and($successNotice['successRatio'])->toBeGreaterThanOrEqual(4.5);
    } finally {
        $client->executeScript("localStorage.removeItem('whosooo-theme'); localStorage.removeItem('whosooo-palette');");
    }
})->with('resetLinkNoticeThemeCases');
