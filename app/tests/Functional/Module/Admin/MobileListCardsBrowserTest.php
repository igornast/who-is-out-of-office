<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Symfony\Component\Panther\Client;

const MOBILE_LIST_CARDS_AVATAR_ROW_SELECTOR = '.datagrid tbody tr[data-id]:has(td.field-image img)';
const MOBILE_LIST_CARDS_ROW_SELECTOR = '.datagrid tbody tr[data-id]';

beforeEach(function (): void {
    static::bootKernel();
    $this->connection = static::getContainer()->get(Connection::class);
});

afterEach(function (): void {
    self::ensureKernelShutdown();
});

function mobileListCardsEmulateViewport(Client $client, int $width, int $height, bool $mobile): void
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Mobile list card tests require a remote WebDriver.');
    }

    $devTools = new ChromeDevToolsDriver($driver);
    $devTools->execute('Emulation.setDeviceMetricsOverride', [
        'width' => $width,
        'height' => $height,
        'deviceScaleFactor' => 1,
        'mobile' => $mobile,
    ]);
}

function mobileListCardsClearViewport(Client $client): void
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Mobile list card tests require a remote WebDriver.');
    }

    $devTools = new ChromeDevToolsDriver($driver);
    $devTools->execute('Emulation.clearDeviceMetricsOverride');
}

function mobileListCardsOpen(Client $client, string $path): void
{
    $client->executeScript(<<<'JS'
        localStorage.removeItem('whosooo-theme');
        localStorage.removeItem('whosooo-palette');
        JS);
    $client->request('GET', $path);
    $client->waitForVisibility('.datagrid tbody tr[data-id]');
    $client->executeScript(<<<'JS'
        const style = document.createElement('style');
        style.textContent = '*::before, *::after, * { transition: none !important; }';
        document.head.appendChild(style);
        JS);
}

function mobileListCardsSetTheme(Client $client, string $mode, ?string $palette = null): void
{
    $client->executeScript(sprintf(
        "document.documentElement.classList.toggle('dark', %s); document.documentElement.classList.toggle('ea-dark-scheme', %s); document.documentElement.dataset.bsTheme = '%s'; document.documentElement.style.colorScheme = '%s'; %s",
        'dark' === $mode ? 'true' : 'false',
        'dark' === $mode ? 'true' : 'false',
        'dark' === $mode ? 'dark' : 'light',
        'dark' === $mode ? 'dark' : 'light',
        null === $palette
            ? 'delete document.documentElement.dataset.palette;'
            : sprintf("document.documentElement.dataset.palette = '%s';", $palette),
    ));
}

function mobileListCardsTokenColor(Client $client, string $token): string
{
    return $client->executeScript(<<<'JS'
        const probe = document.createElement('div');
        probe.style.backgroundColor = `var(${arguments[0]})`;
        document.body.append(probe);
        const color = getComputedStyle(probe).backgroundColor;
        probe.remove();

        return color;
        JS, [$token]);
}

function mobileListCardsMeasureHeader(Client $client, string $rowSelector): array
{
    $script = <<<'JS'
        const row = document.querySelector(arguments[0]);
        row.scrollIntoView({block: 'center'});
        const avatar = row.querySelector(':scope > td.field-image:first-child, :scope > td.batch-actions-selector + td.field-image');
        const title = [...row.querySelectorAll(':scope > td[data-column]')].find(cell => cell !== avatar);
        const toggle = row.querySelector('td.actions .dropdown-toggle');
        const checkboxCell = row.querySelector('td.batch-actions-selector');
        const checkbox = row.querySelector('td.batch-actions-selector input');
        const avatarImage = avatar?.querySelector('img');
        const avatarThumbnail = avatarImage?.closest('.ea-lightbox-thumbnail');
        const rowRect = row.getBoundingClientRect();
        const titleRect = title.getBoundingClientRect();
        const toggleRect = toggle.getBoundingClientRect();
        const avatarRect = avatar?.getBoundingClientRect();
        const avatarImageRect = avatarImage?.getBoundingClientRect();
        const checkboxCellRect = checkboxCell?.getBoundingClientRect();
        const checkboxRect = checkbox?.getBoundingClientRect();
        const isHit = (element, point) => {
            const target = document.elementFromPoint(point.x, point.y);

            return target === element || element.contains(target);
        };
        const overlaps = (first, second) => first && first.bottom > second.top && second.bottom > first.top;
        const rowStyles = getComputedStyle(row);
        const contentWidth = row.clientWidth - parseFloat(rowStyles.paddingInlineStart) - parseFloat(rowStyles.paddingInlineEnd);
        const titleStyles = getComputedStyle(title);
        const titlePaddingInlineStart = parseFloat(titleStyles.paddingInlineStart);
        const tokenProbe = document.createElement('span');
        tokenProbe.style.cssText = 'position: fixed; visibility: hidden; font-size: var(--text-base); font-weight: var(--weight-semibold); color: var(--text-primary); margin-block-start: var(--space-3); padding-inline-start: var(--space-4); padding-block-start: var(--space-6); padding-inline-end: var(--space-8); border-radius: var(--radius-full);';
        document.body.append(tokenProbe);
        const tokenStyles = getComputedStyle(tokenProbe);

        const measurement = {
            titleLabel: getComputedStyle(title, '::before').content,
            titleWidth: titleRect.width,
            contentWidth,
            titleFontSize: titleStyles.fontSize,
            titleFontWeight: titleStyles.fontWeight,
            titleColor: titleStyles.color,
            titlePaddingInlineEnd: titleStyles.paddingInlineEnd,
            titleMinBlockSize: titleStyles.minBlockSize,
            titleContentRight: titleRect.right - parseFloat(titleStyles.paddingInlineEnd),
            toggleLeft: toggleRect.left,
            toggleTopGap: toggleRect.top - rowRect.top,
            toggleRightGap: rowRect.right - toggleRect.right,
            toggleOverlapsTitle: overlaps(toggleRect, titleRect),
            toggleHit: isHit(toggle, {x: toggleRect.left + toggleRect.width / 2, y: toggleRect.top + toggleRect.height / 2}),
            avatarExists: Boolean(avatar),
            avatarLabel: avatar ? getComputedStyle(avatar, '::before').content : null,
            avatarWidth: avatarImageRect?.width ?? null,
            avatarHeight: avatarImageRect?.height ?? null,
            avatarObjectFit: avatarImage ? getComputedStyle(avatarImage).objectFit : null,
            avatarBorderRadius: avatarImage ? getComputedStyle(avatarImage).borderRadius : null,
            avatarHit: avatarImageRect ? (() => {
                const target = document.elementFromPoint(avatarImageRect.left + avatarImageRect.width / 2, avatarImageRect.top + avatarImageRect.height / 2);

                return target === avatarImage || avatarThumbnail?.contains(target) === true;
            })() : false,
            avatarLeftOffset: avatarRect ? avatarRect.left - rowRect.left : null,
            avatarTopOffset: avatarRect ? avatarRect.top - rowRect.top : null,
            avatarOverlapsTitle: avatarRect ? overlaps(avatarRect, titleRect) : false,
            avatarTitleSpacingValid: avatarRect ? avatarRect.right <= titleRect.left + titlePaddingInlineStart + 1 : false,
            checkboxExists: Boolean(checkbox),
            checkboxLeftOffset: checkboxCellRect ? checkboxCellRect.left - rowRect.left : null,
            checkboxTopOffset: checkboxCellRect ? checkboxCellRect.top - rowRect.top : null,
            checkboxRight: checkboxRect?.right ?? null,
            avatarLeft: avatarRect?.left ?? null,
            checkboxOverlapsTitle: checkboxRect ? overlaps(checkboxRect, titleRect) : false,
            checkboxHit: checkboxRect ? isHit(checkbox, {x: checkboxRect.left + checkboxRect.width / 2, y: checkboxRect.top + checkboxRect.height / 2}) : false,
            checkboxTitleSpacingValid: checkboxRect ? checkboxRect.right <= titleRect.left + titlePaddingInlineStart + 1 : false,
            rowBorderLeft: parseFloat(rowStyles.borderLeftWidth),
            rowBorderTop: parseFloat(rowStyles.borderTopWidth),
            tokenTextBase: tokenStyles.fontSize,
            tokenWeightSemibold: tokenStyles.fontWeight,
            tokenTextPrimary: tokenStyles.color,
            tokenRadiusFull: tokenStyles.borderTopLeftRadius,
            tokenSpace3: parseFloat(tokenStyles.marginBlockStart),
            tokenSpace4: parseFloat(tokenStyles.paddingInlineStart),
            tokenSpace6: parseFloat(tokenStyles.paddingBlockStart),
            tokenSpace8: tokenStyles.paddingInlineEnd,
        };

        tokenProbe.remove();

        return measurement;
        JS;

    return $client->executeScript($script, [$rowSelector]);
}

it('keeps a long email inside its card on a 375px phone on :dataset', function (string $path): void {
    $originalEmail = 'sofia.bergstrom@whoisooo.app';
    $longEmail = sprintf('%s@%s.example', str_repeat('averylongmailbox', 6), str_repeat('subdomain', 6));
    $this->connection->executeStatement('UPDATE user SET email = ? WHERE email = ?', [$longEmail, $originalEmail]);
    $client = null;

    try {
        $client = createPantherClient();
        loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, sprintf('%s?query=%s', $path, urlencode($longEmail)));

        $measurement = $client->executeScript(<<<'JS'
            const row = document.querySelector('.datagrid tbody tr[data-id]');
            const email = row.querySelector('td[data-column="email"]');
            const rowRect = row.getBoundingClientRect();
            const cellRights = [...row.querySelectorAll(':scope > td')].map(cell => cell.getBoundingClientRect().right);

            return {
                innerWidth: window.innerWidth,
                pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                datagridOverflow: (() => {
                    const scroll = document.querySelector('.datagrid-scroll');
                    return scroll.scrollWidth - scroll.clientWidth;
                })(),
                rowRight: rowRect.right,
                maxCellRight: Math.max(...cellRights),
                emailText: email.textContent.trim(),
                overflowWrap: getComputedStyle(email).overflowWrap,
                display: getComputedStyle(row).display,
            };
            JS);

        expect($measurement['innerWidth'])->toBe(375)
            ->and($measurement['emailText'])->toStartWith(substr($longEmail, 0, 40))
            ->and($measurement['pageOverflow'])->toBeLessThanOrEqual(0)
            ->and($measurement['datagridOverflow'])->toBeLessThanOrEqual(0)
            ->and($measurement['maxCellRight'])->toBeLessThanOrEqual($measurement['rowRight'] + 1)
            ->and($measurement['rowRight'])->toBeLessThanOrEqual($measurement['innerWidth'])
            ->and($measurement['overflowWrap'])->toBe('anywhere')
            ->and($measurement['display'])->toBe('grid');
    } finally {
        $this->connection->executeStatement('UPDATE user SET email = ? WHERE email = ?', [$originalEmail, $longEmail]);
        if ($client instanceof Client) {
            mobileListCardsClearViewport($client);
        }
    }
})->with([
    '/app/dashboard/my-organization',
    '/app/dashboard/team/members',
]);

it('keeps every mobile list card as wide as the datagrid content on a 375px phone', function (string $path): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, $path);

        $measurement = $client->executeScript(<<<'JS'
            const scroll = document.querySelector('.datagrid-scroll');
            const scrollStyles = getComputedStyle(scroll);
            const contentWidth = scroll.clientWidth
                - parseFloat(scrollStyles.paddingInlineStart)
                - parseFloat(scrollStyles.paddingInlineEnd);
            const cardWidths = [...document.querySelectorAll('.datagrid tbody tr[data-id]')]
                .map(card => card.getBoundingClientRect().width);

            return {
                contentWidth,
                cardWidthDeltas: cardWidths.map(width => Math.abs(width - contentWidth)),
            };
            JS);

        expect($measurement['cardWidthDeltas'])->each->toBeLessThanOrEqual(1);
    } finally {
        mobileListCardsClearViewport($client);
    }
})->with([
    '/app/dashboard/leave-request',
    '/app/dashboard/team/leave-requests',
    '/app/dashboard/my-organization',
    '/app/dashboard/team/members',
    '/app/dashboard/settings/public-holidays',
    '/app/dashboard/leave-request-type',
]);

it('lays out leave request rows as separate two-column cards on a 375px phone on :dataset', function (string $path): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, $path);

        $measurement = $client->executeScript(<<<'JS'
            const datagrid = document.querySelector('.datagrid');
            const tbody = datagrid.querySelector('tbody');
            const cardRows = [...tbody.querySelectorAll(':scope > tr[data-id]')];
            const rows = cardRows.slice(0, 3);
            const pairCells = rows.flatMap(row => [...row.querySelectorAll('td[data-column]')].slice(1));
            const labels = pairCells.map(cell => getComputedStyle(cell, '::before').content);
            const labelPositions = pairCells.map(cell => getComputedStyle(cell, '::before').position);
            const minBlockSizes = pairCells.map(cell => getComputedStyle(cell).minBlockSize);
            const lefts = [...new Set(pairCells.map(cell => Math.round(cell.getBoundingClientRect().left)))];
            const rowRects = rows.map(row => row.getBoundingClientRect());
            const scroll = document.querySelector('.datagrid-scroll');
            const scrollRect = scroll.getBoundingClientRect();
            const tokenProbe = document.createElement('span');
            tokenProbe.style.cssText = 'position: absolute; border: 1px solid var(--border-light); border-radius: var(--radius-md); box-shadow: var(--shadow-sm); font-size: var(--text-xs); font-weight: var(--weight-semibold); color: var(--text-muted); padding: var(--space-1); gap: var(--space-3); margin-block-end: var(--space-3);';
            const cardPaddingProbe = document.createElement('span');
            cardPaddingProbe.style.padding = 'var(--space-4)';
            document.body.append(tokenProbe);
            document.body.append(cardPaddingProbe);
            const tokenStyles = getComputedStyle(tokenProbe);
            const cardPaddingStyles = getComputedStyle(cardPaddingProbe);
            const firstRow = cardRows[0];
            const firstRowStyles = getComputedStyle(firstRow);
            const fieldCells = [...firstRow.querySelectorAll(':scope > td[data-column]')];
            const titleCell = fieldCells[0];
            const dateColumns = ['startDate', 'endDate'];
            const cellsExpectedToHaveZeroPadding = fieldCells
                .filter(cell => cell !== titleCell && !dateColumns.includes(cell.dataset.column));
            const cellStyles = fieldCells.map(cell => getComputedStyle(cell));
            fieldCells.forEach(cell => { cell.style.fontSize = '20px'; });
            const labelStyles = fieldCells.map(cell => getComputedStyle(cell, '::before'));
            fieldCells.forEach(cell => { cell.style.fontSize = ''; });
            const scrollStyles = getComputedStyle(scroll);
            const tokenValues = {
                borderLight: tokenStyles.borderTopColor,
                radiusMd: tokenStyles.borderTopLeftRadius,
                shadowSm: tokenStyles.boxShadow,
                space1: tokenStyles.paddingTop,
                space3: tokenStyles.gap,
                space3Margin: tokenStyles.marginBlockEnd,
                space4: cardPaddingStyles.padding,
                textXs: tokenStyles.fontSize,
                weightSemibold: tokenStyles.fontWeight,
                textMuted: tokenStyles.color,
            };
            tokenProbe.remove();
            cardPaddingProbe.remove();

            return {
                tracks: getComputedStyle(rows[0]).gridTemplateColumns.split(' ').length,
                labels,
                labelPositions,
                minBlockSizes,
                distinctLefts: lefts.length,
                rowGaps: rowRects.slice(1).map((rect, index) => rect.top - rowRects[index].bottom),
                firstRowLeft: rowRects[0].left - scrollRect.left,
                scrollPaddingTop: scrollStyles.paddingTop,
                scrollPaddingBottom: scrollStyles.paddingBottom,
                tokenSpace1: tokenValues.space1,
                tokenSpace3: tokenValues.space3,
                tokenSpace3Margin: tokenValues.space3Margin,
                tokenSpace4: tokenValues.space4,
                tableBackgroundColor: getComputedStyle(datagrid).backgroundColor,
                tableBorderWidth: getComputedStyle(datagrid).borderTopWidth,
                tableBoxShadow: getComputedStyle(datagrid).boxShadow,
                tbodyBoxShadow: getComputedStyle(tbody).boxShadow,
                cardBorderWidth: firstRowStyles.borderTopWidth,
                cardBorderColor: firstRowStyles.borderTopColor,
                cardBorderRadius: firstRowStyles.borderTopLeftRadius,
                cardBoxShadow: firstRowStyles.boxShadow,
                cardGap: firstRowStyles.gap,
                cardPadding: firstRowStyles.padding,
                cardMarginBlockEnd: firstRowStyles.marginBlockEnd,
                tokenBorderLight: tokenValues.borderLight,
                tokenRadiusMd: tokenValues.radiusMd,
                tokenShadowSm: tokenValues.shadowSm,
                cellBorderWidths: cellStyles.map(style => ({
                    top: style.borderTopWidth,
                    right: style.borderRightWidth,
                    bottom: style.borderBottomWidth,
                    left: style.borderLeftWidth,
                })),
                cellBoxShadows: cellStyles.map(style => style.boxShadow),
                cellPaddings: cellsExpectedToHaveZeroPadding.map(cell => {
                    const style = getComputedStyle(cell);

                    return {
                        top: style.paddingTop,
                        right: style.paddingRight,
                        bottom: style.paddingBottom,
                        left: style.paddingLeft,
                        inlineStart: style.paddingInlineStart,
                        inlineEnd: style.paddingInlineEnd,
                    };
                }),
                labelFontSizes: labelStyles.map(style => style.fontSize),
                labelFontWeights: labelStyles.map(style => style.fontWeight),
                labelColors: labelStyles.map(style => style.color),
                labelMarginBlockEnds: labelStyles.map(style => style.marginBlockEnd),
                labelWidthDeltas: fieldCells.slice(1).map((cell, index) => {
                    const style = getComputedStyle(cell);
                    const contentWidth = cell.clientWidth
                        - parseFloat(style.paddingInlineStart)
                        - parseFloat(style.paddingInlineEnd);

                    return Math.abs(parseFloat(labelStyles[index + 1].width) - contentWidth);
                }),
                labelPaddings: labelStyles.map(style => ({
                    top: style.paddingTop,
                    right: style.paddingRight,
                    bottom: style.paddingBottom,
                    left: style.paddingLeft,
                })),
                tokenTextXs: tokenValues.textXs,
                tokenWeightSemibold: tokenValues.weightSemibold,
                tokenTextMuted: tokenValues.textMuted,
            };
            JS);

        expect($measurement['tracks'])->toBe(2)
            ->and($measurement['labels'])->each->not->toBeIn(['none', '""'])
            ->and($measurement['labelPositions'])->each->toBe('static')
            ->and($measurement['minBlockSizes'])->each->toBe('0px')
            ->and($measurement['distinctLefts'])->toBe(2)
            ->and($measurement['rowGaps'])->each->toBeGreaterThanOrEqual(8)
            ->and($measurement['firstRowLeft'])->toBeGreaterThanOrEqual(3)
            ->and($measurement['scrollPaddingTop'])->toBe($measurement['tokenSpace1'])
            ->and($measurement['scrollPaddingBottom'])->toBe($measurement['tokenSpace1'])
            ->and($measurement['tableBackgroundColor'])->toBe('rgba(0, 0, 0, 0)')
            ->and($measurement['tableBorderWidth'])->toBe('0px')
            ->and($measurement['tableBoxShadow'])->toBe('none')
            ->and($measurement['tbodyBoxShadow'])->toBe('none')
            ->and($measurement['cardBorderWidth'])->toBe('1px')
            ->and($measurement['cardBorderColor'])->toBe($measurement['tokenBorderLight'])
            ->and($measurement['cardBorderRadius'])->toBe($measurement['tokenRadiusMd'])
            ->and($measurement['cardBoxShadow'])->toBe($measurement['tokenShadowSm'])
            ->and($measurement['cardGap'])->toBe($measurement['tokenSpace3'])
            ->and($measurement['cardPadding'])->toBe($measurement['tokenSpace4'])
            ->and($measurement['cardMarginBlockEnd'])->toBe($measurement['tokenSpace3Margin'])
            ->and($measurement['cellBorderWidths'])->each->toMatchArray([
                'top' => '0px',
                'right' => '0px',
                'bottom' => '0px',
                'left' => '0px',
            ])
            ->and($measurement['cellBoxShadows'])->each->toBe('none')
            ->and($measurement['cellPaddings'])->each->toMatchArray([
                'top' => '0px',
                'right' => '0px',
                'bottom' => '0px',
                'left' => '0px',
                'inlineStart' => '0px',
                'inlineEnd' => '0px',
            ])
            ->and($measurement['labelFontSizes'])->each->toBe($measurement['tokenTextXs'])
            ->and($measurement['labelFontWeights'])->each->toBe($measurement['tokenWeightSemibold'])
            ->and($measurement['labelColors'])->each->toBe($measurement['tokenTextMuted'])
            ->and($measurement['labelMarginBlockEnds'])->each->toBe($measurement['tokenSpace1'])
            ->and($measurement['labelWidthDeltas'])->each->toBeNumeric()
            ->and($measurement['labelWidthDeltas'])->each->toBeLessThanOrEqual(1)
            ->and($measurement['labelPaddings'])->each->toMatchArray([
                'top' => '0px',
                'right' => '0px',
                'bottom' => '0px',
                'left' => '0px',
            ]);
    } finally {
        mobileListCardsClearViewport($client);
    }
})->with([
    '/app/dashboard/leave-request',
    '/app/dashboard/team/leave-requests',
]);

it('wraps a long synthetic card label on a 375px phone', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, '/app/dashboard/team/members');

        $measurement = $client->executeScript(<<<'JS'
            const cell = document.querySelector('.datagrid tbody tr[data-id] td[data-column="email"]');
            const originalHeight = cell.getBoundingClientRect().height;
            cell.dataset.label = 'A deliberately long synthetic label that must wrap across multiple lines on a phone';
            const labelStyle = getComputedStyle(cell, '::before');
            const lineHeight = Number.parseFloat(labelStyle.lineHeight);
            const wrappedHeight = cell.getBoundingClientRect().height;

            return {
                heightIncrease: wrappedHeight - originalHeight,
                lineHeight,
                cellScrollHeight: cell.scrollHeight,
                cellClientHeight: cell.clientHeight,
            };
            JS);

        expect($measurement['heightIncrease'])->toBeGreaterThan($measurement['lineHeight'])
            ->and($measurement['cellScrollHeight'])->toBe($measurement['cellClientHeight']);
    } finally {
        mobileListCardsClearViewport($client);
    }
});

it('keeps the desktop table at the 768px boundary on :dataset', function (string $path): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 768, 1024, false);
        mobileListCardsOpen($client, $path);

        $measurement = $client->executeScript(<<<'JS'
            const row = document.querySelector('.datagrid tbody tr[data-id]');
            const header = document.querySelector('.datagrid thead');
            const cell = row.querySelector('td[data-column]');
            const startDate = row.querySelector('td[data-column="startDate"]');

            const measurement = {
                innerWidth: window.innerWidth,
                rowDisplay: getComputedStyle(row).display,
                headerDisplay: getComputedStyle(header).display,
                labelContent: getComputedStyle(cell, '::before').content,
                startDateBackground: startDate ? getComputedStyle(startDate).backgroundColor : null,
            };

            return measurement;
            JS);
        $measurement['primarySubtle'] = mobileListCardsTokenColor($client, '--primary-subtle');

        expect($measurement['innerWidth'])->toBe(768)
            ->and($measurement['rowDisplay'])->toBe('table-row')
            ->and($measurement['headerDisplay'])->toBe('table-header-group')
            ->and($measurement['labelContent'])->toBe('none');

        if ('/app/dashboard/leave-request' === $path) {
            expect($measurement['startDateBackground'])->not->toBe($measurement['primarySubtle']);
        }
    } finally {
        mobileListCardsClearViewport($client);
    }
})->with([
    '/app/dashboard/leave-request',
    '/app/dashboard/my-organization',
]);

it('highlights the dates with theme tokens on a 375px phone on :dataset', function (string $path): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, $path);

        $measurements = [];
        foreach ([
            ['light', null],
            ['dark', null],
            ['light', 'sunset'],
            ['dark', 'sunset'],
        ] as [$mode, $palette]) {
            mobileListCardsSetTheme($client, $mode, $palette);
            $measurements[] = $client->executeScript(<<<'JS'
                const row = [...document.querySelectorAll('tbody tr[data-id]')].find(candidate =>
                    candidate.querySelector('td[data-column="startDate"]')
                    && candidate.querySelector('td[data-column="endDate"]')
                    && candidate.querySelector('td[data-column="leaveType"]')
                );
                row.scrollIntoView({block: 'center'});
                const startDate = row.querySelector('td[data-column="startDate"]');
                const endDate = row.querySelector('td[data-column="endDate"]');
                const leaveType = row.querySelector('td[data-column="leaveType"]');
                const pagination = document.querySelector('.list-pagination');
                const footer = document.querySelector('.content-panel-footer');
                const radiusProbe = document.createElement('div');
                radiusProbe.style.borderRadius = 'var(--radius-md)';
                const dateRadiusProbe = document.createElement('div');
                dateRadiusProbe.style.borderRadius = 'var(--radius-sm)';
                const paddingProbe = document.createElement('div');
                paddingProbe.style.padding = 'var(--space-1) var(--space-2)';
                document.body.append(radiusProbe);
                document.body.append(dateRadiusProbe);
                document.body.append(paddingProbe);
                const borderProbe = document.createElement('div');
                borderProbe.style.border = '1px solid var(--border-light)';
                document.body.append(borderProbe);
                const measurement = {
                    startDateBackground: getComputedStyle(startDate).backgroundColor,
                    endDateBackground: getComputedStyle(endDate).backgroundColor,
                    leaveTypeBackground: getComputedStyle(leaveType).backgroundColor,
                    rowBackground: getComputedStyle(row).backgroundColor,
                    paginationBorder: getComputedStyle(pagination).borderLeftWidth,
                    paginationBorderColor: getComputedStyle(pagination).borderLeftColor,
                    paginationBorderStyle: getComputedStyle(pagination).borderLeftStyle,
                    paginationRadius: getComputedStyle(pagination).borderTopLeftRadius,
                    borderLight: getComputedStyle(borderProbe).borderLeftColor,
                    radiusMd: getComputedStyle(radiusProbe).borderTopLeftRadius,
                    dateRadius: getComputedStyle(startDate).borderTopLeftRadius,
                    dateRadiusToken: getComputedStyle(dateRadiusProbe).borderTopLeftRadius,
                    datePaddingTop: getComputedStyle(startDate).paddingTop,
                    datePaddingRight: getComputedStyle(startDate).paddingRight,
                    datePaddingBottom: getComputedStyle(startDate).paddingBottom,
                    datePaddingLeft: getComputedStyle(startDate).paddingLeft,
                    datePaddingTopToken: getComputedStyle(paddingProbe).paddingTop,
                    datePaddingRightToken: getComputedStyle(paddingProbe).paddingRight,
                    datePaddingBottomToken: getComputedStyle(paddingProbe).paddingBottom,
                    datePaddingLeftToken: getComputedStyle(paddingProbe).paddingLeft,
                    footerBackground: getComputedStyle(footer).backgroundColor,
                };
                radiusProbe.remove();
                dateRadiusProbe.remove();
                paddingProbe.remove();
                borderProbe.remove();

                return measurement;
                JS);

            $measurements[array_key_last($measurements)]['primarySubtle'] = mobileListCardsTokenColor($client, '--primary-subtle');
            $measurements[array_key_last($measurements)]['appSurface'] = mobileListCardsTokenColor($client, '--app-surface');
        }

        foreach ($measurements as $measurement) {
            expect($measurement['startDateBackground'])->toBe($measurement['primarySubtle'])
                ->and($measurement['endDateBackground'])->toBe($measurement['primarySubtle'])
                ->and($measurement['leaveTypeBackground'])->toBe('rgba(0, 0, 0, 0)')
                ->and($measurement['rowBackground'])->toBe($measurement['appSurface'])
                ->and($measurement['paginationBorder'])->toBe('1px')
                ->and($measurement['paginationBorderColor'])->toBe($measurement['borderLight'])
                ->and($measurement['paginationBorderStyle'])->toBe('solid')
                ->and($measurement['paginationRadius'])->toBe($measurement['radiusMd'])
                ->and($measurement['dateRadius'])->toBe($measurement['dateRadiusToken'])
                ->and($measurement['datePaddingTop'])->toBe($measurement['datePaddingTopToken'])
                ->and($measurement['datePaddingRight'])->toBe($measurement['datePaddingRightToken'])
                ->and($measurement['datePaddingBottom'])->toBe($measurement['datePaddingBottomToken'])
                ->and($measurement['datePaddingLeft'])->toBe($measurement['datePaddingLeftToken']);
        }

        expect($measurements[0]['primarySubtle'])->not->toBe($measurements[1]['primarySubtle'])
            ->and($measurements[0]['primarySubtle'])->not->toBe($measurements[2]['primarySubtle'])
            ->and($measurements[1]['primarySubtle'])->not->toBe($measurements[3]['primarySubtle'])
            ->and($measurements[1]['footerBackground'])->toBe('rgba(0, 0, 0, 0)')
            ->and($measurements[3]['footerBackground'])->toBe('rgba(0, 0, 0, 0)');
    } finally {
        mobileListCardsClearViewport($client);
    }
})->with([
    '/app/dashboard/leave-request',
    '/app/dashboard/team/leave-requests',
]);

it('keeps card cells transparent on hover in dark mode at 375px', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, false);
        mobileListCardsOpen($client, '/app/dashboard/leave-request');
        mobileListCardsSetTheme($client, 'dark');
        expect($client->executeScript("return localStorage.getItem('whosooo-theme');"))->toBeNull();
        $client->wait(5)->until(static fn (): bool => (bool) $client->executeScript(<<<'JS'
            const row = [...document.querySelectorAll('tbody tr[data-id]')].find(candidate =>
                candidate.querySelector('td[data-column="startDate"]')
                && candidate.querySelector('td[data-column="leaveType"]')
            );

            return !!row
                && document.fonts.status === 'loaded'
                && [...row.querySelectorAll('img')].every(image => image.complete);
            JS));
        $client->executeScript(<<<'JS'
            const row = [...document.querySelectorAll('tbody tr[data-id]')].find(candidate =>
                candidate.querySelector('td[data-column="startDate"]')
                && candidate.querySelector('td[data-column="leaveType"]')
            );
            row.setAttribute('data-mobile-hover-target', '');
            row.scrollIntoView({block: 'center'});
            JS);
        $client->getMouse()->mouseMoveTo('tbody tr[data-mobile-hover-target] td[data-column="leaveType"]');

        $measurement = $client->executeScript(<<<'JS'
            const row = document.querySelector('tbody tr[data-mobile-hover-target]');
            const leaveType = row.querySelector('td[data-column="leaveType"]');
            const startDate = row.querySelector('td[data-column="startDate"]');
            const endDate = row.querySelector('td[data-column="endDate"]');
            const measurement = {
                rowHovered: row.matches(':hover'),
                leaveTypeBackground: getComputedStyle(leaveType).backgroundColor,
                rowBackground: getComputedStyle(row).backgroundColor,
                startDateBackground: getComputedStyle(startDate).backgroundColor,
                endDateBackground: getComputedStyle(endDate).backgroundColor,
            };

            return measurement;
            JS);
        $appSurface = mobileListCardsTokenColor($client, '--app-surface');
        $primarySubtle = mobileListCardsTokenColor($client, '--primary-subtle');

        expect($measurement['rowHovered'])->toBeTrue()
            ->and($measurement['leaveTypeBackground'])->toBe('rgba(0, 0, 0, 0)')
            ->and($measurement['rowBackground'])->toBe($appSurface)
            ->and($measurement['startDateBackground'])->toBe($primarySubtle)
            ->and($measurement['endDateBackground'])->toBe($primarySubtle);

        $client->request('GET', '/app/dashboard/leave-request');
        $client->waitForVisibility('.datagrid tbody tr[data-id]');
        $themeState = $client->executeScript(<<<'JS'
            return {
                dark: document.documentElement.classList.contains('dark'),
                themeKey: localStorage.getItem('whosooo-theme'),
            };
            JS);

        expect($themeState['dark'])->toBeFalse()
            ->and($themeState['themeKey'])->toBeNull();
    } finally {
        mobileListCardsClearViewport($client);
    }
});

it('builds the card header on a 375px phone on :dataset', function (string $path): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, $path);

        $hasAvatar = str_contains($path, 'my-organization') || str_contains($path, 'team/members');
        $hasCheckbox = str_contains($path, 'team/leave-requests');
        $rowSelector = $hasAvatar ? MOBILE_LIST_CARDS_AVATAR_ROW_SELECTOR : MOBILE_LIST_CARDS_ROW_SELECTOR;

        if ($hasAvatar) {
            $client->waitForVisibility(sprintf('%s td.field-image img', $rowSelector));
        }

        $measurement = mobileListCardsMeasureHeader($client, $rowSelector);

        expect($measurement['titleLabel'])->toBe('none')
            ->and($measurement['titleWidth'])->toBeGreaterThanOrEqual($measurement['contentWidth'] - 1)
            ->and($measurement['titleWidth'])->toBeLessThanOrEqual($measurement['contentWidth'] + 1)
            ->and($measurement['titleFontSize'])->toBe($measurement['tokenTextBase'])
            ->and($measurement['titleFontWeight'])->toBe($measurement['tokenWeightSemibold'])
            ->and($measurement['titleColor'])->toBe($measurement['tokenTextPrimary'])
            ->and($measurement['titlePaddingInlineEnd'])->toBe($measurement['tokenSpace8'])
            ->and($measurement['titleContentRight'])->toBeLessThanOrEqual($measurement['toggleLeft'])
            ->and(abs($measurement['toggleTopGap'] - ($measurement['rowBorderTop'] + $measurement['tokenSpace3'])))->toBeLessThanOrEqual(1)
            ->and(abs($measurement['toggleRightGap'] - ($measurement['rowBorderLeft'] + $measurement['tokenSpace3'])))->toBeLessThanOrEqual(1)
            ->and($measurement['toggleOverlapsTitle'])->toBeTrue()
            ->and($measurement['toggleHit'])->toBeTrue()
            ->and($measurement['avatarExists'])->toBe($hasAvatar)
            ->and($measurement['checkboxExists'])->toBe($hasCheckbox);

        if ($hasAvatar) {
            expect($measurement['avatarLabel'])->toBe('none')
                ->and($measurement['avatarWidth'])->toBe(32)
                ->and($measurement['avatarHeight'])->toBe(32)
                ->and($measurement['avatarObjectFit'])->toBe('cover')
                ->and($measurement['avatarBorderRadius'])->toBe($measurement['tokenRadiusFull'])
                ->and($measurement['avatarHit'])->toBeTrue()
                ->and($measurement['titleMinBlockSize'])->toBe($measurement['tokenSpace8'])
                ->and(abs($measurement['avatarLeftOffset'] - ($measurement['rowBorderLeft'] + $measurement['tokenSpace4'])))->toBeLessThanOrEqual(1)
                ->and(abs($measurement['avatarTopOffset'] - ($measurement['rowBorderTop'] + $measurement['tokenSpace3'])))->toBeLessThanOrEqual(1)
                ->and($measurement['avatarOverlapsTitle'])->toBeTrue()
                ->and($measurement['avatarTitleSpacingValid'])->toBeTrue();
        }

        if ($hasCheckbox) {
            expect($measurement['checkboxHit'])->toBeTrue()
                ->and(abs($measurement['checkboxLeftOffset'] - ($measurement['rowBorderLeft'] + $measurement['tokenSpace4'])))->toBeLessThanOrEqual(1)
                ->and(abs($measurement['checkboxTopOffset'] - ($measurement['rowBorderTop'] + $measurement['tokenSpace4'])))->toBeLessThanOrEqual(1)
                ->and($measurement['checkboxOverlapsTitle'])->toBeTrue()
                ->and($measurement['checkboxTitleSpacingValid'])->toBeTrue();
        }

        $client->getCrawler()->filter('tr[data-id] .dropdown-actions > .dropdown-toggle')->first()->click();
        $client->waitForVisibility('.dropdown-menu.show');
    } finally {
        mobileListCardsClearViewport($client);
    }
})->with([
    '/app/dashboard/leave-request',
    '/app/dashboard/team/leave-requests',
    '/app/dashboard/my-organization',
    '/app/dashboard/team/members',
]);

it('places a batch checkbox and an avatar together in the card header on a 375px phone', function (): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, '/app/dashboard/team/members');
        $client->waitForVisibility(sprintf('%s td.field-image img', MOBILE_LIST_CARDS_AVATAR_ROW_SELECTOR));
        $client->executeScript(<<<'JS'
            const row = document.querySelector(arguments[0]);
            row.scrollIntoView({block: 'center'});
            const cell = document.createElement('td');
            cell.className = 'batch-actions-selector';
            cell.innerHTML = '<div class="form-check"><input type="checkbox" class="form-check-input form-batch-checkbox"></div>';
            row.prepend(cell);
            const image = row.querySelector('td.field-image img');
            image.setAttribute('width', '80');
            image.setAttribute('height', '40');
            image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="40"><rect width="80" height="40" fill="teal"/></svg>');
            JS, [MOBILE_LIST_CARDS_AVATAR_ROW_SELECTOR]);

        $measurement = mobileListCardsMeasureHeader($client, MOBILE_LIST_CARDS_AVATAR_ROW_SELECTOR);
        expect($measurement['titleLabel'])->toBe('none')
            ->and($measurement['titleWidth'])->toBeGreaterThanOrEqual($measurement['contentWidth'] - 1)
            ->and($measurement['titleWidth'])->toBeLessThanOrEqual($measurement['contentWidth'] + 1)
            ->and($measurement['titleFontSize'])->toBe($measurement['tokenTextBase'])
            ->and($measurement['titleFontWeight'])->toBe($measurement['tokenWeightSemibold'])
            ->and($measurement['titleColor'])->toBe($measurement['tokenTextPrimary'])
            ->and($measurement['titlePaddingInlineEnd'])->toBe($measurement['tokenSpace8'])
            ->and($measurement['titleContentRight'])->toBeLessThanOrEqual($measurement['toggleLeft'])
            ->and($measurement['checkboxExists'])->toBeTrue()
            ->and($measurement['checkboxHit'])->toBeTrue()
            ->and(abs($measurement['checkboxLeftOffset'] - ($measurement['rowBorderLeft'] + $measurement['tokenSpace4'])))->toBeLessThanOrEqual(1)
            ->and(abs($measurement['checkboxTopOffset'] - ($measurement['rowBorderTop'] + $measurement['tokenSpace4'])))->toBeLessThanOrEqual(1)
            ->and($measurement['checkboxRight'])->toBeLessThanOrEqual($measurement['avatarLeft'])
            ->and($measurement['checkboxOverlapsTitle'])->toBeTrue()
            ->and($measurement['checkboxTitleSpacingValid'])->toBeTrue()
            ->and($measurement['avatarExists'])->toBeTrue()
            ->and($measurement['avatarLabel'])->toBe('none')
            ->and($measurement['avatarWidth'])->toBe(32)
            ->and($measurement['avatarHeight'])->toBe(32)
            ->and($measurement['avatarObjectFit'])->toBe('cover')
            ->and($measurement['avatarBorderRadius'])->toBe($measurement['tokenRadiusFull'])
            ->and($measurement['avatarHit'])->toBeTrue()
            ->and($measurement['titleMinBlockSize'])->toBe($measurement['tokenSpace8'])
            ->and(abs($measurement['avatarLeftOffset'] - ($measurement['rowBorderLeft'] + $measurement['tokenSpace4'] + $measurement['tokenSpace6'])))->toBeLessThanOrEqual(1)
            ->and(abs($measurement['avatarTopOffset'] - ($measurement['rowBorderTop'] + $measurement['tokenSpace3'])))->toBeLessThanOrEqual(1)
            ->and($measurement['avatarOverlapsTitle'])->toBeTrue()
            ->and($measurement['avatarTitleSpacingValid'])->toBeTrue();
    } finally {
        mobileListCardsClearViewport($client);
    }
});

it('renders :dataset as cards without horizontal overflow on a 375px phone', function (string $path): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        mobileListCardsEmulateViewport($client, 375, 812, true);
        mobileListCardsOpen($client, $path);

        $measurement = $client->executeScript(<<<'JS'
            const row = document.querySelector('.datagrid tbody tr[data-id]');
            const scroll = document.querySelector('.datagrid-scroll');
            const fields = [...row.querySelectorAll('td.field-boolean, td.field-color')];
            const controls = fields.map(cell => {
                const control = cell.querySelector('.ea-switch, .badge, .color-sample');
                const cellRect = cell.getBoundingClientRect();
                const controlRect = control?.getBoundingClientRect();
                const labelStyle = getComputedStyle(cell, '::before');
                const rawLineHeight = labelStyle.lineHeight;
                const lineHeight = rawLineHeight.endsWith('px')
                    ? Number.parseFloat(labelStyle.lineHeight)
                    : Number.NaN;
                const labelMargin = Number.parseFloat(labelStyle.marginBlockEnd) || 0;
                return {
                    labelPosition: getComputedStyle(cell, '::before').position,
                    labelDisplay: getComputedStyle(cell, '::before').display,
                    controlTop: controlRect?.top ?? null,
                    cellTop: cellRect.top,
                    lineHeight: rawLineHeight,
                    labelBottom: cellRect.top + lineHeight + labelMargin,
                };
            });

            return {
                display: getComputedStyle(row).display,
                pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                datagridOverflow: scroll.scrollWidth - scroll.clientWidth,
                controls,
                switches: row.querySelectorAll('.ea-switch').length,
                badges: row.querySelectorAll('.badge').length,
                colors: row.querySelectorAll('.color-sample').length,
            };
            JS);

        expect($measurement['display'])->toBe('grid')
            ->and($measurement['pageOverflow'])->toBeLessThanOrEqual(0)
            ->and($measurement['datagridOverflow'])->toBeLessThanOrEqual(0);

        foreach ($measurement['controls'] as $control) {
            expect($control['labelPosition'])->toBe('static')
                ->and($control['labelDisplay'])->toBe('block')
                ->and($control['lineHeight'])->toEndWith('px')
                ->and($control['controlTop'])->toBeGreaterThanOrEqual($control['labelBottom']);
        }

        if (str_contains($path, 'leave-request-type')) {
            expect($measurement['switches'])->toBeGreaterThanOrEqual(1)
                ->and($measurement['colors'])->toBeGreaterThanOrEqual(3);
        } else {
            expect($measurement['badges'])->toBeGreaterThanOrEqual(1);
        }
    } finally {
        mobileListCardsClearViewport($client);
    }
})->with([
    '/app/dashboard/settings/public-holidays',
    '/app/dashboard/leave-request-type',
]);
