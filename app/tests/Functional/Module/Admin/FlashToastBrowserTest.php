<?php

declare(strict_types=1);

use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Symfony\Component\Panther\Client;

beforeEach(function (): void {
    static::bootKernel();
});

afterEach(function (): void {
    self::ensureKernelShutdown();
});

function flashToastDevTools(Client $client): ChromeDevToolsDriver
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Flash toast tests require a remote WebDriver.');
    }

    return new ChromeDevToolsDriver($driver);
}

function flashToastSetViewport(Client $client, int $width, int $height): void
{
    flashToastDevTools($client)->execute('Emulation.setDeviceMetricsOverride', [
        'width' => $width,
        'height' => $height,
        'deviceScaleFactor' => 1,
        'mobile' => false,
    ]);
    $client->wait(5)->until(static fn (): bool => $width === (int) $client->executeScript('return window.innerWidth;'));
}

function flashToastClearViewport(Client $client): void
{
    flashToastDevTools($client)->execute('Emulation.clearDeviceMetricsOverride');
}

function flashToastTrigger(Client $client): void
{
    loginUserWithLoginForm($client, 'user@whoisooo.app', '123');
    $client->request('GET', '/app/settings/account-security');
    $client->waitForVisibility('#change_password_form_currentPassword');
    $form = $client->getCrawler()->selectButton('Update Password')->form([
        'change_password_form[currentPassword]' => 'wrong-password',
        'change_password_form[newPassword][first]' => 'newSecurePass123',
        'change_password_form[newPassword][second]' => 'newSecurePass123',
    ]);
    $client->submit($form);
    $client->waitForVisibility('#flash-messages .alert');
}

function flashToastSetTheme(Client $client, string $mode, string $palette): void
{
    $isDark = 'dark' === $mode ? 'true' : 'false';

    $client->executeScript(sprintf(
        "const root = document.documentElement; root.classList.toggle('dark', %s); root.classList.toggle('ea-dark-scheme', %s); root.dataset.bsTheme = '%s'; root.style.colorScheme = '%s'; root.dataset.palette = '%s';",
        $isDark,
        $isDark,
        $mode,
        $mode,
        $palette,
    ));
}

function flashToastMeasure(Client $client): array
{
    return $client->executeScript(<<<'JS'
        const container = document.querySelector('#flash-messages');
        const styles = getComputedStyle(container);

        return {
            viewportWidth: document.documentElement.clientWidth,
            container: {
                backgroundColor: styles.backgroundColor,
                backgroundImage: styles.backgroundImage,
                boxShadow: styles.boxShadow,
                borderWidth: styles.borderWidth,
            },
            alerts: [...container.querySelectorAll('.alert')].map((alert) => {
                const rect = alert.getBoundingClientRect();
                const alertStyles = getComputedStyle(alert);

                return {
                    top: rect.top,
                    right: rect.right,
                    bottom: rect.bottom,
                    width: rect.width,
                    backgroundColor: alertStyles.backgroundColor,
                    boxShadow: alertStyles.boxShadow,
                };
            }),
        };
        JS);
}

function flashToastAssertNothingBehind(array $measurement, string $label): void
{
    $diagnostic = sprintf('%s measurement=%s', $label, json_encode($measurement, JSON_THROW_ON_ERROR));

    expect($measurement['container']['backgroundColor'])->toBe('rgba(0, 0, 0, 0)', $diagnostic)
        ->and($measurement['container']['backgroundImage'])->toBe('none', $diagnostic)
        ->and($measurement['container']['boxShadow'])->toBe('none', $diagnostic)
        ->and($measurement['container']['borderWidth'])->toBe('0px', $diagnostic);
}

function flashToastAssertAlertBox(array $measurement, array $alert): void
{
    $diagnostic = sprintf('measurement=%s', json_encode($measurement, JSON_THROW_ON_ERROR));
    $expectedWidth = min(420, $measurement['viewportWidth'] - 32) - 16;

    expect(abs($alert['width'] - $expectedWidth))->toBeLessThanOrEqual(1, $diagnostic)
        ->and(abs($measurement['viewportWidth'] - $alert['right'] - 24))->toBeLessThanOrEqual(1, $diagnostic);
}

it('shows only the alert of a flash toast in every theme', function (int $width, int $height): void {
    $client = createPantherClient();

    try {
        flashToastTrigger($client);
        flashToastSetViewport($client, $width, $height);

        $measurement = flashToastMeasure($client);
        expect($measurement['alerts'])->toHaveCount(1)
            ->and(abs($measurement['alerts'][0]['top'] - 24))->toBeLessThanOrEqual(1);
        flashToastAssertAlertBox($measurement, $measurement['alerts'][0]);

        foreach (['light', 'dark'] as $mode) {
            foreach (['teal', 'sage', 'sunset', 'lavender'] as $palette) {
                flashToastSetTheme($client, $mode, $palette);
                $themed = flashToastMeasure($client);

                flashToastAssertNothingBehind($themed, sprintf('%s/%s', $mode, $palette));
                expect($themed['alerts'][0]['backgroundColor'])->toStartWith('rgb(')
                    ->and($themed['alerts'][0]['boxShadow'])->not->toBe('none');
            }
        }
    } finally {
        flashToastClearViewport($client);
    }
})->with([
    'desktop' => [1440, 900],
    'phone' => [375, 812],
]);

it('stacks several flash toasts with nothing painted between them', function (): void {
    $client = createPantherClient();

    try {
        flashToastTrigger($client);
        flashToastSetViewport($client, 1440, 900);
        $client->executeScript(<<<'JS'
            const alert = document.querySelector('#flash-messages .alert');
            alert.after(alert.cloneNode(true));
            JS);

        $measurement = flashToastMeasure($client);
        expect($measurement['alerts'])->toHaveCount(2)
            ->and(abs($measurement['alerts'][1]['top'] - $measurement['alerts'][0]['bottom'] - 8))->toBeLessThanOrEqual(1);

        foreach ($measurement['alerts'] as $alert) {
            flashToastAssertAlertBox($measurement, $alert);
        }

        flashToastAssertNothingBehind($measurement, 'stacked');
    } finally {
        flashToastClearViewport($client);
    }
});
