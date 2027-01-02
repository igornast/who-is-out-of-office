<?php

declare(strict_types=1);

use Symfony\Component\Panther\Client;

const HELP_TEXT_PLACES_ON_APP_SETTINGS = [
    'slack card' => '[name$="[slackStatusSyncEnabled]"]',
    'mcp card' => '[name$="[mcpEnabled]"]',
];

const HELP_TEXT_PLACES_ON_PROFILE = [
    'profile info card' => '#subdivision-wrapper',
    'employee of record card' => '[name$="[birthDate]"]',
    'notifications card' => '[name$="[isEmailNotificationsEnabled]"]',
];

function measureHelpTextContrast(Client $client, string $anchorSelector): array
{
    return $client->executeScript(sprintf(
        <<<'JS'
        const anchor = document.querySelector(%s);
        const container = anchor.closest('.settings-card, .modal-content');

        const canvas = document.createElement('canvas');
        canvas.width = 1;
        canvas.height = 1;
        const context = canvas.getContext('2d', {willReadFrequently: true});

        const paint = (color) => {
            context.fillStyle = color;
            context.fillRect(0, 0, 1, 1);
        };
        const pixel = () => Array.from(context.getImageData(0, 0, 1, 1).data);
        const luminance = (rgba) => rgba.slice(0, 3)
            .map((channel) => channel / 255)
            .map((channel) => channel <= 0.03928 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4))
            .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);

        const contrast = (element) => {
            const layers = [];
            let isOpaque = false;
            for (let node = element; node && !isOpaque; node = node.parentElement) {
                const color = getComputedStyle(node).backgroundColor;
                context.clearRect(0, 0, 1, 1);
                paint(color);
                layers.unshift(color);
                isOpaque = pixel()[3] === 255;
            }
            if (!isOpaque) {
                throw new Error('no opaque background behind a help text');
            }

            context.clearRect(0, 0, 1, 1);
            layers.forEach(paint);
            const background = luminance(pixel());
            paint(getComputedStyle(element).color);
            const text = luminance(pixel());

            return (Math.max(text, background) + 0.05) / (Math.min(text, background) + 0.05);
        };

        const selector = '.form-text, .help-text, .form-help, .profile-avatar-hint';

        return [...container.querySelectorAll(selector)]
            .filter((element) => !element.querySelector(selector))
            .filter((element) => element.textContent.trim() !== '' && element.getClientRects().length > 0)
            .map(contrast);
        JS,
        json_encode($anchorSelector, JSON_THROW_ON_ERROR),
    ));
}

function disableTransitions(Client $client): void
{
    $client->executeScript(
        "const style = document.createElement('style'); style.textContent = '* { transition: none !important; }'; document.head.append(style);"
    );
}

it('keeps the help texts of the settings cards and the Slack dialog readable in every theme', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        $tooLow = [];

        foreach (['light', 'dark'] as $mode) {
            foreach (['teal', 'sage', 'sunset', 'lavender'] as $palette) {
                $client->executeScript(sprintf(
                    "localStorage.setItem('whosooo-theme', '%s'); localStorage.setItem('whosooo-palette', '%s');",
                    $mode,
                    $palette,
                ));
                $ratios = [];
                $themes = [];
                $readTheme = "return [document.documentElement.classList.contains('dark') ? 'dark' : 'light', document.documentElement.dataset.palette];";

                $client->request('GET', '/app/settings');
                $client->waitForVisibility('[name$="[slackStatusSyncEnabled]"]');
                disableTransitions($client);
                $themes[] = $client->executeScript($readTheme);
                foreach (HELP_TEXT_PLACES_ON_APP_SETTINGS as $place => $anchor) {
                    $ratios[$place] = measureHelpTextContrast($client, $anchor);
                }

                $client->request('GET', '/app/user/profile');
                $client->waitFor('[data-action="click->slack-config#open"]');
                disableTransitions($client);
                $themes[] = $client->executeScript($readTheme);
                $client->executeScript(<<<'JS'
                    const wrapper = document.getElementById('subdivision-wrapper');
                    if (wrapper.style.display === 'none') {
                        const calendar = document.querySelector('[name$="[holidayCalendar]"]');
                        calendar.value = document.querySelector('#subdivision-select option[data-calendar]').dataset.calendar;
                        calendar.dispatchEvent(new Event('change', {bubbles: true}));
                    }
                    JS);
                foreach (HELP_TEXT_PLACES_ON_PROFILE as $place => $anchor) {
                    $ratios[$place] = measureHelpTextContrast($client, $anchor);
                }

                $client->wait(10)->until(static fn (): bool => (bool) $client->executeScript(<<<'JS'
                    document.querySelector('[data-action="click->slack-config#open"]').click();

                    return document.getElementById('slackConfigModal').classList.contains('show');
                    JS));
                $client->executeScript("document.getElementById('slack-status-sync-wrapper').style.display = '';");
                $ratios['slack dialog'] = measureHelpTextContrast($client, '#slack-member-id-input');

                expect($themes)->toBe([[$mode, $palette], [$mode, $palette]])
                    ->and(array_map(count(...), $ratios))->toBe([
                        'slack card' => 3,
                        'mcp card' => 1,
                        'profile info card' => 2,
                        'employee of record card' => 3,
                        'notifications card' => 1,
                        'slack dialog' => 2,
                    ]);

                foreach ($ratios as $place => $placeRatios) {
                    if (min($placeRatios) < 4.5) {
                        $tooLow[] = sprintf('%s, %s %s: %.2f', $place, $palette, $mode, min($placeRatios));
                    }
                }
            }
        }

        expect($tooLow)->toBe([], implode(PHP_EOL, $tooLow));
    } finally {
        $client->executeScript("localStorage.removeItem('whosooo-theme'); localStorage.removeItem('whosooo-palette');");
    }
});
