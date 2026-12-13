<?php

declare(strict_types=1);

it('defines and translates keys in the English catalogue', function (string $domain, string $key, array $parameters, string $expectedEnglish): void {
    static::bootKernel();
    $translator = static::getContainer()->get('translator');
    $catalogue = $translator->getCatalogue('en');

    expect($catalogue->defines($key, $domain))->toBeTrue()
        ->and($translator->trans($key, $parameters, $domain, 'en'))->toBe($expectedEnglish);
})->with([
    ['admin', 'leave_request.status.pending', [], 'Pending'],
    ['admin', 'leave_request.status.approved', [], 'Approved'],
    ['admin', 'leave_request.status.rejected', [], 'Rejected'],
    ['admin', 'leave_request.status.cancelled', [], 'Cancelled'],
    ['admin', 'leave_request.status.withdrawn', [], 'Withdrawn'],
    ['admin', 'leave_request.action.error.generic', [], 'Something went wrong.'],
    ['admin', 'leave_request.action.error.network', [], 'Network error. Please try again.'],
    ['admin', 'leave_request.new.flash.created', [], 'The leave request has been created.'],
    ['admin', 'crud.team_leave_requests.batch.flash.approved', ['%count%' => 1], '1 leave request(s) approved.'],
    ['admin', 'crud.team_leave_requests.batch.flash.rejected', ['%count%' => 3], '3 leave request(s) rejected.'],
    ['admin', 'crud.app_settings.flash.saved', [], 'Settings updated successfully!'],
    ['messages', 'invitation.flash.activated', [], 'Account activated, please log in.'],
    ['messages', 'ical.holiday_description', ['%name%' => 'Bastille Day'], 'Public holiday Bastille Day'],
    ['admin', 'common.close', [], 'Close'],
    ['admin', 'bottom_nav.label', [], 'Main navigation'],
    ['admin', 'dashboard.work_anniversaries.years_short', ['%count%' => 5], '5y'],
    ['admin', 'dashboard.avatar_alt', ['%first_name%' => 'Jane', '%last_name%' => 'Smith'], 'Jane Smith avatar'],
    ['admin', 'dashboard.slack.member_id', ['%id%' => 'U123'], 'Slack Member ID: U123'],
    ['admin', 'dashboard.recent_requests.duration', ['%count%' => 0], '0 days'],
    ['admin', 'dashboard.recent_requests.duration', ['%count%' => 1], '1 day'],
    ['admin', 'dashboard.recent_requests.duration', ['%count%' => 5], '5 days'],
    ['admin', 'dashboard.recent_requests.duration_short', ['%count%' => 5], '5d'],
    ['admin', 'settings.two_factor.setup.step1.qr_alt', [], 'QR Code'],
    ['admin', 'settings.appearance.palette.teal', [], 'Warm Teal'],
    ['admin', 'settings.appearance.palette.sage', [], 'Sage Green'],
    ['admin', 'settings.appearance.palette.sunset', [], 'Sunset Warm'],
    ['admin', 'settings.appearance.palette.lavender', [], 'Soft Lavender'],
    ['messages', 'welcome.supported_by', [], 'Supported by'],
    ['messages', 'welcome.supported_by_subtitle', [], 'used at fortrabbit'],
    ['messages', 'login.page_title', [], "Who's OOO | Sign In"],
    ['messages', 'login.username_placeholder', [], 'you@company.com'],
]);
