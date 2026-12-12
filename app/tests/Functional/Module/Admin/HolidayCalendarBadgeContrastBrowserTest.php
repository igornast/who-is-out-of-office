<?php

declare(strict_types=1);

dataset('holidayBadgeThemeCases', [
    'light/teal' => ['light', 'teal'],
    'light/sage' => ['light', 'sage'],
    'light/sunset' => ['light', 'sunset'],
    'light/lavender' => ['light', 'lavender'],
    'dark/teal' => ['dark', 'teal'],
    'dark/sage' => ['dark', 'sage'],
    'dark/sunset' => ['dark', 'sunset'],
    'dark/lavender' => ['dark', 'lavender'],
]);

beforeEach(function (): void {
    static::bootKernel();
});

afterEach(function (): void {
    self::ensureKernelShutdown();
});

it('keeps the holiday count badge readable in light and dark mode', function (string $mode, string $palette): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        $client->executeScript(sprintf(
            "localStorage.setItem('whosooo-theme', '%s'); localStorage.setItem('whosooo-palette', '%s');",
            $mode,
            $palette,
        ));
        $client->request('GET', '/app/dashboard/settings/public-holidays');
        $client->waitForVisibility('td[data-column="holidays"] .badge');

        $theme = $client->executeScript(
            "const root = document.documentElement; return {dark: root.classList.contains('ea-dark-scheme'), palette: root.dataset.palette};"
        );

        expect($theme['dark'] ?? null)->toBe('dark' === $mode)
            ->and($theme['palette'] ?? null)->toBe($palette);

        $contrast = $client->executeScript(<<<'JS'
            const badge = document.querySelector('td[data-column="holidays"] .badge');
            if (!badge) return {error: 'holiday count badge not found'};

            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            const ctx = canvas.getContext('2d', {willReadFrequently: true});
            const sentinel = '#010203';

            const readColor = (value) => {
                ctx.clearRect(0, 0, 1, 1);
                ctx.fillStyle = sentinel;
                ctx.fillStyle = value;
                if (ctx.fillStyle === sentinel) return {error: String(value)};
                ctx.fillRect(0, 0, 1, 1);
                const data = ctx.getImageData(0, 0, 1, 1).data;
                return {pixel: [data[0], data[1], data[2], data[3]]};
            };

            const paint = (value) => {
                ctx.fillStyle = sentinel;
                ctx.fillStyle = value;
                if (ctx.fillStyle === sentinel) return {error: String(value)};
                ctx.fillRect(0, 0, 1, 1);
                return null;
            };

            const backgroundLayers = [];
            let opaqueBackground = null;
            for (let node = badge; node; node = node.parentElement) {
                const result = readColor(getComputedStyle(node).backgroundColor);
                if (result.error) return {error: result.error};
                backgroundLayers.push(result.pixel);
                if (result.pixel[3] === 255) {
                    opaqueBackground = result.pixel;
                    break;
                }
            }
            if (!opaqueBackground) return {error: 'no opaque background found'};

            ctx.clearRect(0, 0, 1, 1);
            for (const pixel of [...backgroundLayers].reverse()) {
                const error = paint(`rgba(${pixel[0]}, ${pixel[1]}, ${pixel[2]}, ${pixel[3] / 255})`);
                if (error) return error;
            }
            const background = Array.from(ctx.getImageData(0, 0, 1, 1).data);

            ctx.clearRect(0, 0, 1, 1);
            let error = paint(`rgb(${background[0]}, ${background[1]}, ${background[2]})`);
            if (error) return error;
            error = paint(getComputedStyle(badge).color);
            if (error) return error;
            const text = Array.from(ctx.getImageData(0, 0, 1, 1).data);

            const luminance = (pixel) => pixel.slice(0, 3)
                .map((channel) => channel / 255)
                .map((channel) => channel <= 0.03928
                    ? channel / 12.92
                    : Math.pow((channel + 0.055) / 1.055, 2.4))
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);

            const backgroundLuminance = luminance(background);
            const textLuminance = luminance(text);

            return {
                ratio: (Math.max(backgroundLuminance, textLuminance) + 0.05) / (Math.min(backgroundLuminance, textLuminance) + 0.05),
                background,
                text,
            };
            JS);

        expect($contrast['error'] ?? null)->toBeNull()
            ->and($contrast['ratio'] ?? 0)->toBeGreaterThanOrEqual(4.5);
    } finally {
        $client->executeScript(<<<'JS'
            localStorage.removeItem('whosooo-theme');
            localStorage.removeItem('whosooo-palette');
            JS);
    }
})->with('holidayBadgeThemeCases');
