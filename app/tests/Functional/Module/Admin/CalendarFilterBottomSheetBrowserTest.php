<?php

declare(strict_types=1);

use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Symfony\Component\Panther\Client;

function calendarFilterSheetEmulateViewport(Client $client, int $width, int $height, bool $mobile): void
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Calendar filter tests require a remote WebDriver.');
    }

    $devTools = new ChromeDevToolsDriver($driver);
    $devTools->execute('Emulation.setDeviceMetricsOverride', [
        'width' => $width,
        'height' => $height,
        'deviceScaleFactor' => 1,
        'mobile' => $mobile,
    ]);
}

function calendarFilterSheetClearViewport(Client $client): void
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Calendar filter tests require a remote WebDriver.');
    }

    $devTools = new ChromeDevToolsDriver($driver);
    $devTools->execute('Emulation.clearDeviceMetricsOverride');
}

function calendarFilterSheetMeasure(Client $client, string $dropdownId, string $toggleId): array
{
    return $client->executeScript(sprintf(
        <<<'JS'
        const dropdown = document.getElementById(%s);
        const toggle = document.getElementById(%s);
        const rect = dropdown.getBoundingClientRect();
        const toggleRect = toggle.getBoundingClientRect();
        const visibleOptions = [...dropdown.querySelectorAll('.cal-multiselect-option')]
            .filter(option => option.offsetParent !== null)
            .map(option => option.getBoundingClientRect().height);

        return {
            position: getComputedStyle(dropdown).position,
            top: rect.top,
            bottom: rect.bottom,
            left: rect.left,
            right: rect.right,
            width: rect.width,
            height: rect.height,
            toggleBottom: toggleRect.bottom,
            innerWidth: window.innerWidth,
            innerHeight: window.innerHeight,
            clientWidth: document.documentElement.clientWidth,
            topbarBottom: document.querySelector('.content-top').getBoundingClientRect().bottom,
            lowestOptionHit: dropdown.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.bottom - 12)),
            minOptionHeight: visibleOptions.length ? Math.min(...visibleOptions) : 0,
        };
        JS,
        json_encode($dropdownId, JSON_THROW_ON_ERROR),
        json_encode($toggleId, JSON_THROW_ON_ERROR),
    ));
}

function calendarFilterSheetOpen(Client $client, string $toggleId, string $dropdownId): void
{
    $client->executeScript(sprintf(
        'document.getElementById(%s).click();',
        json_encode($toggleId, JSON_THROW_ON_ERROR),
    ));
    $client->wait(5)->until(static fn (): bool => (bool) $client->executeScript(sprintf(
        'return document.getElementById(%s).classList.contains("open");',
        json_encode($dropdownId, JSON_THROW_ON_ERROR),
    )));
}

it('opens :dataset filter as a bottom sheet on a 375px phone', function (string $toggleId, string $dropdownId): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 375, 812, true);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        calendarFilterSheetOpen($client, $toggleId, $dropdownId);

        $measurement = calendarFilterSheetMeasure($client, $dropdownId, $toggleId);
        $diag = sprintf('position=%s height=%.1f width=%.1f', $measurement['position'], $measurement['height'], $measurement['width']);

        expect($measurement['innerWidth'])->toBe(375)
            ->and($measurement['height'])->toBeGreaterThan(40.0, $diag)
            ->and($measurement['position'])->toBe('fixed', $diag)
            ->and(abs($measurement['bottom'] - $measurement['innerHeight']))->toBeLessThanOrEqual(1)
            ->and($measurement['left'])->toBeLessThanOrEqual(1)
            ->and(abs($measurement['right'] - $measurement['clientWidth']))->toBeLessThanOrEqual(1)
            ->and(abs($measurement['width'] - $measurement['clientWidth']))->toBeLessThanOrEqual(1)
            ->and($measurement['height'])->toBeLessThanOrEqual($measurement['innerHeight'] * 0.6 + 1)
            ->and($measurement['top'])->toBeGreaterThanOrEqual($measurement['topbarBottom'])
            ->and($measurement['lowestOptionHit'])->toBeTrue()
            ->and($measurement['minOptionHeight'])->toBeGreaterThanOrEqual(44);
    } finally {
        calendarFilterSheetClearViewport($client);
    }
})->with([
    ['cal-type-toggle', 'cal-type-dropdown'],
    ['cal-status-toggle', 'cal-status-dropdown'],
    ['cal-person-toggle', 'cal-person-dropdown'],
]);

it('scrolls the colleagues list inside the sheet on a 375px phone', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 375, 812, true);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        calendarFilterSheetOpen($client, 'cal-person-toggle', 'cal-person-dropdown');

        $list = $client->executeScript(<<<'JS'
            const options = document.getElementById('cal-person-options');
            const rect = options.getBoundingClientRect();
            const sheet = document.getElementById('cal-person-dropdown').getBoundingClientRect();

            return {
                overflowY: getComputedStyle(options).overflowY,
                scrollHeight: options.scrollHeight,
                clientHeight: options.clientHeight,
                bottom: rect.bottom,
                sheetBottom: sheet.bottom,
            };
            JS);

        expect($list['overflowY'])->toBe('auto')
            ->and($list['scrollHeight'] > $list['clientHeight'])->toBeTrue()
            ->and($list['bottom'])->toBeLessThanOrEqual($list['sheetBottom'] + 1);

        $client->executeScript("document.getElementById('cal-person-options').scrollTop = 200;");
        expect($client->executeScript("return document.getElementById('cal-person-options').scrollTop;"))->toBeGreaterThan(0);
    } finally {
        calendarFilterSheetClearViewport($client);
    }
});

it('keeps the colleague sheet in place while searching on a 375px phone', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 375, 812, true);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        calendarFilterSheetOpen($client, 'cal-person-toggle', 'cal-person-dropdown');

        $top = (float) $client->executeScript("return document.getElementById('cal-person-dropdown').getBoundingClientRect().top;");
        $client->executeScript("const s = document.getElementById('cal-person-search'); s.value = 'novak'; s.dispatchEvent(new Event('input', {bubbles: true}));");

        $visibleOptions = $client->executeScript("return [...document.querySelectorAll('#cal-person-options .cal-multiselect-option')].filter(option => option.offsetParent !== null).length;");
        $topAfterSearch = (float) $client->executeScript("return document.getElementById('cal-person-dropdown').getBoundingClientRect().top;");

        expect($visibleOptions)->toBe(1)
            ->and(abs($topAfterSearch - $top))->toBeLessThanOrEqual(1);
    } finally {
        calendarFilterSheetClearViewport($client);
    }
});

it('closes the sheet when tapping outside on a 375px phone', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 375, 812, true);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        calendarFilterSheetOpen($client, 'cal-type-toggle', 'cal-type-dropdown');
        $client->executeScript("document.querySelector('.cal-page-title').click();");
        $client->wait(5)->until(static fn (): bool => !(bool) $client->executeScript("return document.getElementById('cal-type-dropdown').classList.contains('open');"));

        expect($client->executeScript("return getComputedStyle(document.getElementById('cal-type-dropdown')).display;"))->toBe('none');
    } finally {
        calendarFilterSheetClearViewport($client);
    }
});

it('opens the dropdown under its toggle at the 768px boundary', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 768, 1024, false);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        calendarFilterSheetOpen($client, 'cal-type-toggle', 'cal-type-dropdown');

        $measurement = calendarFilterSheetMeasure($client, 'cal-type-dropdown', 'cal-type-toggle');
        $diag = sprintf('position=%s height=%.1f width=%.1f', $measurement['position'], $measurement['height'], $measurement['width']);

        expect($measurement['innerWidth'])->toBe(768)
            ->and($measurement['height'])->toBeGreaterThan(40.0, $diag)
            ->and($measurement['position'])->toBe('absolute', $diag)
            ->and(abs($measurement['top'] - ($measurement['toggleBottom'] + 4)))->toBeLessThanOrEqual(1);
    } finally {
        calendarFilterSheetClearViewport($client);
    }
});

it('keeps the desktop dropdown under its toggle at 1440px', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 1440, 900, false);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        calendarFilterSheetOpen($client, 'cal-type-toggle', 'cal-type-dropdown');

        $measurement = calendarFilterSheetMeasure($client, 'cal-type-dropdown', 'cal-type-toggle');
        $diag = sprintf('position=%s height=%.1f width=%.1f', $measurement['position'], $measurement['height'], $measurement['width']);

        expect($measurement['innerWidth'])->toBe(1440)
            ->and($measurement['height'])->toBeGreaterThan(40.0, $diag)
            ->and($measurement['position'])->toBe('absolute', $diag)
            ->and(abs($measurement['top'] - ($measurement['toggleBottom'] + 4)))->toBeLessThanOrEqual(1);
    } finally {
        calendarFilterSheetClearViewport($client);
    }
});

it('emulates the calendar filter test viewports', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        calendarFilterSheetEmulateViewport($client, 375, 812, true);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        expect($client->executeScript('return window.innerWidth;'))->toBe(375);

        calendarFilterSheetEmulateViewport($client, 768, 1024, false);
        $client->request('GET', '/app/calendar');
        $client->waitFor('#calendar.fc');
        expect($client->executeScript('return window.innerWidth;'))->toBe(768);
    } finally {
        calendarFilterSheetClearViewport($client);
    }
});
