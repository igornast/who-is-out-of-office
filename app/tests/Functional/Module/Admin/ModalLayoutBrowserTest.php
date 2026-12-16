<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Entity\UserSlackIntegration;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Symfony\Component\Panther\Client;

beforeEach(function (): void {
    static::bootKernel();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
});

afterEach(function (): void {
    try {
        if (isset($this->entityManager)) {
            $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
            if ($user instanceof User) {
                $user->isTwoFactorEnabled = false;
                $this->entityManager->flush();
            }
        }
    } finally {
        self::ensureKernelShutdown();
    }
});

function modalLayoutSetViewport(Client $client, int $width, int $height): void
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Modal layout tests require a remote WebDriver.');
    }

    $devTools = new ChromeDevToolsDriver($driver);
    $devTools->execute('Emulation.setDeviceMetricsOverride', [
        'width' => $width,
        'height' => $height,
        'deviceScaleFactor' => 1,
        'mobile' => false,
    ]);
}

function modalLayoutClearViewport(Client $client): void
{
    $driver = $client->getWebDriver();

    if (!$driver instanceof RemoteWebDriver) {
        throw new RuntimeException('Modal layout tests require a remote WebDriver.');
    }

    $devTools = new ChromeDevToolsDriver($driver);
    $devTools->execute('Emulation.clearDeviceMetricsOverride');
}

function modalLayoutWaitUntilOpen(Client $client, string $selector): void
{
    $json = json_encode($selector, JSON_THROW_ON_ERROR);

    $client->wait(5)->until(static fn (): bool => (bool) $client->executeScript(sprintf(
        'const modal = document.querySelector(%s); const dialog = modal.querySelector(".modal-dialog");'
        .'return modal.classList.contains("show") && 0 === dialog.getAnimations().length && "1" === getComputedStyle(dialog).opacity;',
        $json,
    )));
}

function modalLayoutOpen(Client $client, string $selector): void
{
    $json = json_encode($selector, JSON_THROW_ON_ERROR);

    $client->executeScript(sprintf('bootstrap.Modal.getOrCreateInstance(document.querySelector(%s)).show();', $json));
    modalLayoutWaitUntilOpen($client, $selector);
}

function modalLayoutOpenCalendarWithAllManagersExpanded(Client $client): void
{
    $client->request('GET', '/app/user/profile');
    $client->waitFor('button[data-bs-target="#calendarCustomizeModal"]');
    modalLayoutOpen($client, '#calendarCustomizeModal');
    $client->waitForVisibility('#calendarCustomizeSections');
    modalLayoutWaitUntilOpen($client, '#calendarCustomizeModal');
    $client->executeScript(<<<'JS'
        const list = document.getElementById('calendarCustomizeTeamList');
        const nextCollapsed = () => list.querySelector('[data-action="toggle-expand"][aria-expanded="false"]');
        for (let button = nextCollapsed(); button; button = nextCollapsed()) { button.click(); }
        JS);
}

function modalLayoutWaitForElement(Client $client, string $selector): void
{
    $json = json_encode($selector, JSON_THROW_ON_ERROR);

    $client->wait(5)->until(static fn (): bool => (bool) $client->executeScript(sprintf(
        'return Boolean(document.querySelector(%s));',
        $json,
    )));
}

function modalLayoutMeasureModal(Client $client, string $selector): array
{
    $json = json_encode($selector, JSON_THROW_ON_ERROR);

    return $client->executeScript(sprintf(<<<'JS'
        const modal = document.querySelector(%s);
        const content = modal.querySelector('.modal-content');
        const header = modal.querySelector('.modal-header');
        const body = modal.querySelector('.modal-body');
        const footer = modal.querySelector('.modal-footer');
        const contentRect = content.getBoundingClientRect();
        const contentStyles = getComputedStyle(content);
        const inner = {
            left: contentRect.left + parseFloat(contentStyles.borderLeftWidth),
            right: contentRect.right - parseFloat(contentStyles.borderRightWidth),
            top: contentRect.top + parseFloat(contentStyles.borderTopWidth),
            bottom: contentRect.bottom - parseFloat(contentStyles.borderBottomWidth),
        };
        const readRect = (element) => {
            if (!element) return null;
            const rect = element.getBoundingClientRect();
            return {left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom};
        };
        const visibleButtons = footer ? [...footer.querySelectorAll('.btn')].filter((button) => {
            const rect = button.getBoundingClientRect();
            const styles = getComputedStyle(button);
            return rect.width > 0 && rect.height > 0 && 'none' !== styles.display && 'hidden' !== styles.visibility;
        }) : [];
        const buttonRects = visibleButtons.map(readRect);
        const footerStyles = footer ? getComputedStyle(footer) : null;
        const bodyStyles = body ? getComputedStyle(body) : null;
        const bodyContent = body?.querySelector('.modal-body-content');
        const bodyContentRect = readRect(bodyContent);
        const footerRect = readRect(footer);
        const headerRect = readRect(header);
        const titleRect = readRect(header?.querySelector('.modal-title'));

        return {
            inner,
            header: headerRect,
            headerTitle: titleRect,
            footer: footerRect,
            bodyContent: bodyContentRect,
            bodyPadding: bodyStyles?.padding ?? null,
            bodyBackground: bodyStyles?.backgroundColor ?? null,
            contentBackground: contentStyles.backgroundColor,
            footerBackground: footerStyles?.backgroundColor ?? null,
            footerRadius: footerStyles ? parseFloat(footerStyles.borderBottomLeftRadius) : null,
            footerRadiusRight: footerStyles ? parseFloat(footerStyles.borderBottomRightRadius) : null,
            contentRadius: parseFloat(contentStyles.borderBottomLeftRadius),
            contentRadiusRight: parseFloat(contentStyles.borderBottomRightRadius),
            contentBorder: parseFloat(contentStyles.borderBottomWidth),
            buttonRects,
        };
        JS, $json));
}

function modalLayoutAssertModalEdges(array $measurement, string $label, bool $expectedHeader, int $expectedButtons): void
{
    $diagnostic = sprintf('%s measurement=%s', $label, json_encode($measurement, JSON_THROW_ON_ERROR));
    $inner = $measurement['inner'];

    expect(null !== $measurement['header'])->toBe($expectedHeader, $diagnostic)
        ->and($measurement['footer'])->not->toBeNull($diagnostic)
        ->and(count($measurement['buttonRects']))->toBe($expectedButtons, $diagnostic);

    if ($expectedHeader) {
        expect(abs($measurement['header']['left'] - $inner['left']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and(abs($measurement['header']['right'] - $inner['right']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and(abs($measurement['header']['top'] - $inner['top']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and(abs($measurement['headerTitle']['left'] - $inner['left'] - 16))->toBeLessThanOrEqual(1, $diagnostic)
            ->and($measurement['headerTitle']['top'] - $measurement['header']['top'])->toBeGreaterThanOrEqual(11, $diagnostic)
            ->and($measurement['header']['bottom'] - $measurement['headerTitle']['bottom'])->toBeGreaterThanOrEqual(11, $diagnostic);
    }

    expect(abs($measurement['footer']['left'] - $inner['left']))->toBeLessThanOrEqual(1, $diagnostic)
        ->and(abs($measurement['footer']['right'] - $inner['right']))->toBeLessThanOrEqual(1, $diagnostic)
        ->and(abs($measurement['footer']['bottom'] - $inner['bottom']))->toBeLessThanOrEqual(1, $diagnostic)
        ->and(abs($measurement['footerRadius'] - ($measurement['contentRadius'] - $measurement['contentBorder'])))->toBeLessThanOrEqual(1, $diagnostic)
        ->and(abs($measurement['footerRadiusRight'] - ($measurement['contentRadiusRight'] - $measurement['contentBorder'])))->toBeLessThanOrEqual(1, $diagnostic)
        ->and($measurement['footerBackground'])->not->toBe('rgba(0, 0, 0, 0)', $diagnostic)
        ->and($measurement['footerBackground'])->not->toBe($measurement['contentBackground'], $diagnostic);

    foreach ($measurement['buttonRects'] as $button) {
        expect($button['left'] - $measurement['footer']['left'])->toBeGreaterThanOrEqual(15, $diagnostic)
            ->and($measurement['footer']['right'] - $button['right'])->toBeGreaterThanOrEqual(15, $diagnostic)
            ->and($button['top'] - $measurement['footer']['top'])->toBeGreaterThanOrEqual(15, $diagnostic)
            ->and($measurement['footer']['bottom'] - $button['bottom'])->toBeGreaterThanOrEqual(15, $diagnostic);
    }
}

it('keeps Save and Cancel reachable while a long calendar list scrolls', function (int $width, int $height): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        modalLayoutSetViewport($client, $width, $height);
        modalLayoutOpenCalendarWithAllManagersExpanded($client);

        $measurement = $client->executeScript(<<<'JS'
            const modal = document.querySelector('#calendarCustomizeModal');
            const body = modal.querySelector('.modal-body');
            const save = modal.querySelector('#calendarCustomizeSaveBtn');
            const cancel = modal.querySelector('.modal-footer [data-bs-dismiss="modal"]');
            const title = modal.querySelector('#calendarCustomizeModalLabel');
            const close = modal.querySelector('.modal-header .btn-close');
            const header = modal.querySelector('.modal-header');
            const footer = modal.querySelector('.modal-footer');
            const lastSection = modal.querySelector('.cc-section:last-of-type');
            const hittable = (element) => {
                const box = element.getBoundingClientRect();
                return element.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
            };
            const read = () => ({
                save: hittable(save),
                cancel: hittable(cancel),
                title: hittable(title),
                close: hittable(close),
                bodyScrollHeight: body.scrollHeight,
                bodyClientHeight: body.clientHeight,
                bodyOverflowY: getComputedStyle(body).overflowY,
                bodyScrollTop: body.scrollTop,
                lastSectionBottom: lastSection.getBoundingClientRect().bottom,
                bodyBottom: body.getBoundingClientRect().bottom,
                headerTop: header.getBoundingClientRect().top,
                footerTop: footer.getBoundingClientRect().top,
            });
            const before = read();
            body.scrollTop = body.scrollHeight;
            const after = read();

            return {
                innerWidth: window.innerWidth,
                innerHeight: window.innerHeight,
                before,
                after,
            };
            JS);
        $diagnostic = sprintf(
            'viewport=%dx%d measurement=%s',
            $width,
            $height,
            json_encode($measurement, JSON_THROW_ON_ERROR),
        );

        expect($measurement['innerWidth'])->toBe($width, $diagnostic)
            ->and($measurement['innerHeight'])->toBe($height, $diagnostic)
            ->and($measurement['after']['bodyScrollHeight'])->toBeGreaterThan($measurement['after']['bodyClientHeight'], $diagnostic)
            ->and($measurement['after']['bodyOverflowY'])->toBeIn(['auto', 'scroll'], $diagnostic)
            ->and($measurement['before']['save'])->toBeTrue($diagnostic)
            ->and($measurement['before']['cancel'])->toBeTrue($diagnostic)
            ->and($measurement['before']['title'])->toBeTrue($diagnostic)
            ->and($measurement['before']['close'])->toBeTrue($diagnostic)
            ->and($measurement['after']['save'])->toBeTrue($diagnostic)
            ->and($measurement['after']['cancel'])->toBeTrue($diagnostic)
            ->and($measurement['after']['title'])->toBeTrue($diagnostic)
            ->and($measurement['after']['close'])->toBeTrue($diagnostic)
            ->and($measurement['after']['bodyScrollTop'])->toBeGreaterThan(0, $diagnostic)
            ->and($measurement['after']['lastSectionBottom'])->toBeLessThanOrEqual($measurement['after']['bodyBottom'], $diagnostic)
            ->and(abs($measurement['before']['headerTop'] - $measurement['after']['headerTop']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and(abs($measurement['before']['footerTop'] - $measurement['after']['footerTop']))->toBeLessThanOrEqual(1, $diagnostic);
    } finally {
        modalLayoutClearViewport($client);
    }
})->with([
    'desktop' => [1440, 900],
    'phone' => [375, 812],
    'short phone' => [375, 480],
    'landscape phone' => [812, 375],
]);

it('shows the save result when the calendar list is scrolled down', function (int $responseStatus, string $messageSelector): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        modalLayoutSetViewport($client, 1440, 900);
        modalLayoutOpenCalendarWithAllManagersExpanded($client);

        expect((int) $client->executeScript(<<<'JS'
            const body = document.querySelector('#calendarCustomizeModal .modal-body');
            body.scrollTop = body.scrollHeight;
            return body.scrollTop;
            JS))->toBeGreaterThan(0);

        $client->executeScript(sprintf(<<<'JS'
            window.fetch = () => Promise.resolve(new Response('', {status: %d}));
            JS, $responseStatus));
        $client->executeScript('window.setTimeout = () => 0;');
        $client->executeScript('document.querySelector("#calendarCustomizeSaveBtn").click();');

        $client->wait(5)->until(static fn (): bool => (bool) $client->executeScript(sprintf(
            'return !document.querySelector(%s).classList.contains("d-none");',
            json_encode($messageSelector, JSON_THROW_ON_ERROR),
        )));

        expect((bool) $client->executeScript(sprintf(<<<'JS'
            const element = document.querySelector(%s);
            const box = element.getBoundingClientRect();
            return element.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
            JS, json_encode($messageSelector, JSON_THROW_ON_ERROR))))->toBeTrue();
    } finally {
        modalLayoutClearViewport($client);
    }
})->with([
    'error' => [500, '#calendarCustomizeError'],
    'success' => [200, '#calendarCustomizeSuccess'],
]);

it('stretches the modal header and footer to the edges and gives the buttons room', function (string $selector, string $email, string $path, bool $expectedHeader, int $expectedButtons, bool $withSlackIntegration): void {
    $client = createPantherClient();
    $slackIntegration = null;

    try {
        if ('#regenerateCodesConfirmModal' === $selector) {
            $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
            $user->isTwoFactorEnabled = true;
            $user->totpSecret = null;
            $this->entityManager->flush();
        }

        if ($withSlackIntegration) {
            $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
            $slackIntegration = new UserSlackIntegration($user, 'U-MODAL-LAYOUT');
            $user->slackIntegration = $slackIntegration;
            $this->entityManager->persist($slackIntegration);
            $this->entityManager->flush();
        }

        loginUserWithLoginForm($client, $email, '123');

        modalLayoutSetViewport($client, 1440, 900);
        $client->request('GET', $path);

        if ('#action-confirm-modal' === $selector) {
            $client->waitForVisibility('.table-action-btn.approve[data-lr-action="approve"]');
            $client->executeScript('document.querySelector(\'.table-action-btn.approve[data-lr-action="approve"]\').click();');
            modalLayoutWaitUntilOpen($client, $selector);
            expect((bool) $client->executeScript(<<<'JS'
                return [...document.querySelectorAll('#action-confirm-modal [data-modal]')].every((element) => element.textContent.trim().length > 0);
                JS))->toBeTrue();
        } else {
            modalLayoutWaitForElement($client, $selector);
            if ($withSlackIntegration) {
                $client->executeScript("document.querySelector('[data-action=\"click->slack-config#open\"]').click();");
                modalLayoutWaitUntilOpen($client, $selector);
                $client->waitForVisibility('#slackDisconnectBtn');
            } else {
                modalLayoutOpen($client, $selector);
            }
        }

        $desktop = modalLayoutMeasureModal($client, $selector);
        modalLayoutSetViewport($client, 375, 812);
        $client->wait(5)->until(static fn (): bool => 375 === (int) $client->executeScript('return window.innerWidth;'));
        $phone = modalLayoutMeasureModal($client, $selector);

        modalLayoutAssertModalEdges($desktop, sprintf('%s desktop', $selector), $expectedHeader, $expectedButtons);
        modalLayoutAssertModalEdges($phone, sprintf('%s phone', $selector), $expectedHeader, $expectedButtons);

        if (count($phone['buttonRects']) > 1) {
            $buttonRows = array_unique(array_map(static fn (array $button): int => (int) round($button['top']), $phone['buttonRects']));
            expect(count($buttonRows))->toBe(count($phone['buttonRects']), sprintf('%s phone measurement=%s', $selector, json_encode($phone, JSON_THROW_ON_ERROR)));
        }
    } finally {
        try {
            modalLayoutClearViewport($client);
        } finally {
            if ($slackIntegration instanceof UserSlackIntegration) {
                $this->entityManager->remove($slackIntegration);
                $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email])->slackIntegration = null;
                $this->entityManager->flush();
            }
        }
    }
})->with([
    'calendar' => ['#calendarCustomizeModal', 'admin@whoisooo.app', '/app/user/profile', true, 2, false],
    'slack without disconnect' => ['#slackConfigModal', 'admin@whoisooo.app', '/app/user/profile', true, 2, false],
    'slack with disconnect' => ['#slackConfigModal', 'admin@whoisooo.app', '/app/user/profile', true, 3, true],
    'regenerate calendar' => ['#regenerateConfirmModal', 'admin@whoisooo.app', '/app/user/profile', true, 2, false],
    'action confirmation' => ['#action-confirm-modal', 'admin@whoisooo.app', '/app/dashboard', true, 2, false],
    'regenerate backup codes' => ['#regenerateCodesConfirmModal', 'user@whoisooo.app', '/app/settings/account-security', true, 2, false],
    'batch action' => ['#modal-batch-action', 'admin@whoisooo.app', '/app/dashboard/team/leave-requests', false, 2, false],
    'action confirmation modal' => ['#modal-action-confirmation', 'admin@whoisooo.app', '/app/dashboard/team/leave-requests', false, 2, false],
]);

it('keeps the EasyAdmin filters and sort modals intact', function (int $width, int $height): void {
    $client = createPantherClient();
    loginUserWithLoginForm($client, 'admin@whoisooo.app', '123');

    try {
        modalLayoutSetViewport($client, $width, $height);
        $client->request('GET', '/app/dashboard/team/leave-requests');
        $client->waitForVisibility('.action-filters-button');
        $client->executeScript('document.querySelector(\'.action-filters-button\').click();');
        $client->waitForVisibility('#modal-filters form');
        modalLayoutWaitUntilOpen($client, '#modal-filters');
        $filters = modalLayoutMeasureModal($client, '#modal-filters');
        $diagnostic = sprintf('filters viewport=%dx%d measurement=%s', $width, $height, json_encode($filters, JSON_THROW_ON_ERROR));

        expect(abs($filters['header']['left'] - $filters['inner']['left']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and(abs($filters['header']['right'] - $filters['inner']['right']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and(abs($filters['header']['top'] - $filters['inner']['top']))->toBeLessThanOrEqual(1, $diagnostic)
            ->and($filters['bodyPadding'])->toBe('0px', $diagnostic)
            ->and((bool) $client->executeScript(<<<'JS'
                const button = document.querySelector('#modal-apply-button');
                const box = button.getBoundingClientRect();
                return button.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
                JS))->toBeTrue($diagnostic)
            ->and($filters['bodyBackground'])->toBe('rgba(0, 0, 0, 0)', $diagnostic);

        $client->executeScript('bootstrap.Modal.getInstance(document.querySelector(\'#modal-filters\')).hide();');
        modalLayoutOpen($client, '#modal-batch-action');
        $batch = modalLayoutMeasureModal($client, '#modal-batch-action');
        $batchDiagnostic = sprintf('batch viewport=%dx%d measurement=%s', $width, $height, json_encode($batch, JSON_THROW_ON_ERROR));
        expect($batch['bodyBackground'])->toBe('rgba(0, 0, 0, 0)', $batchDiagnostic);

        $client->executeScript('bootstrap.Modal.getInstance(document.querySelector(\'#modal-batch-action\')).hide();');
        modalLayoutOpen($client, '#modal-action-confirmation');
        $confirmation = modalLayoutMeasureModal($client, '#modal-action-confirmation');
        $confirmationDiagnostic = sprintf('confirmation viewport=%dx%d measurement=%s', $width, $height, json_encode($confirmation, JSON_THROW_ON_ERROR));
        expect($confirmation['bodyBackground'])->toBe('rgba(0, 0, 0, 0)', $confirmationDiagnostic);

        $client->executeScript('bootstrap.Modal.getInstance(document.querySelector(\'#modal-action-confirmation\')).hide();');
        modalLayoutOpen($client, '#modal-sort');
        $sort = modalLayoutMeasureModal($client, '#modal-sort');
        $sortDiagnostic = sprintf('sort viewport=%dx%d measurement=%s', $width, $height, json_encode($sort, JSON_THROW_ON_ERROR));
        expect(abs($sort['bodyContent']['left'] - $sort['inner']['left'] - 16))->toBeLessThanOrEqual(1, $sortDiagnostic)
            ->and(abs($sort['inner']['right'] - $sort['bodyContent']['right'] - 16))->toBeLessThanOrEqual(1, $sortDiagnostic)
            ->and(abs($sort['bodyContent']['top'] - $sort['inner']['top'] - 16))->toBeLessThanOrEqual(1, $sortDiagnostic)
            ->and(abs($sort['inner']['bottom'] - $sort['bodyContent']['bottom'] - 16))->toBeLessThanOrEqual(1, $sortDiagnostic)
            ->and($sort['bodyBackground'])->toBe('rgba(0, 0, 0, 0)', $sortDiagnostic);
    } finally {
        modalLayoutClearViewport($client);
    }
})->with([
    'desktop' => [1440, 900],
    'phone' => [375, 812],
]);
