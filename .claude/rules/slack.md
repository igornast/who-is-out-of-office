---
paths:
  - "app/src/Infrastructure/Slack/**"
  - "app/tests/**/Slack/**"
---

# Slack rules

## Slack Integration

Run weekly digest (typically scheduled for Mondays at 8am):
```bash
php bin/console slack:weekly_digest
```

**Weekly digest scheduling:** day, time, and timezone are configurable in
`App Settings → Weekly Digest Schedule` (`slack.weekly_digest_day` / `_time` / `_timezone`)
and run by `App\\Infrastructure\\Slack\\Schedule\\WeeklyDigestScheduleProvider`
(`#[AsSchedule('weekly_digest')]`) using `DynamicWeeklyDigestTrigger`. Symfony's scheduler
caches the next run date, so `WeeklyDigestScheduleReloadListener` re-reads the digest settings
after every worker loop (`WorkerRunningEvent`) and, when they changed, rebuilds the schedule in
the running worker. The trigger never returns a date before the last time the worker read the old
settings (or now, after a read failure), so a change never sends a catch-up digest for slots before
that. A new slot that already passed this week waits until next week. Settings are
written atomically (temp file and rename) because the worker reads the same file. The settings
directory must be writable by the PHP user; a single-file bind mount of `APP_SETTINGS_FILE` is
not supported. The schedule still fires when `SLACK_ENABLED=false`, but the digest sends nothing;
its day, time and timezone fields are hidden in App Settings. Production must run:

```bash
php bin/console messenger:consume scheduler_default scheduler_weekly_digest async
```

## Slack Integration
- **Enabled switch**: `SLACK_ENABLED` defaults to `true`. Missing, empty or whitespace-only values keep Slack on, as do `true`, `yes`, `on` (any case) and any non-zero number. Anything else, a typo included, turns it off. When off, the profile Slack row and modal, App Settings Slack and weekly digest cards, topbar status, dashboard Slack card and integrations Slack card are hidden. Profile birthday and work-anniversary help, and invitation birthday help, use dashboard wording instead. Facade sends, `slack:sync-statuses` and `slack:weekly_digest` do nothing, and clicks on old Slack messages get an empty response. Stored settings stay as they are. The admin-token store, revoke and presence check are not guarded.
- **Approval workflow**: Admins and managers can approve/reject leave requests via Slack buttons. The person is found by Slack member ID and must be an active user who passes `LeaveRequestFacadeInterface::canDecide()`, the same rule the voter uses. Otherwise nothing changes and only that person gets a reply with the reason (`SendDecisionRefusalCommandHandler`, texts in `app/translations/slack.en.yaml`)
- **Request mode**: `slack.request_mode` (`SlackRequestModeEnum`) decides the last block of a new request message: Approve and Reject buttons (`interactive`, the default, also for a missing or unknown value) or a "View request" link to the Team Leave Requests detail page (`informational`). The interactive endpoint doesn't read it, so buttons on older messages keep working
- **Direct sending**: `framework.notifier.message_bus` is `false`, so `ChatterInterface::send()` returns the sent message and its id can be stored for the auto-approval update. Slack errors reach the caller as Notifier `TransportException`. Test this through the container chatter with a fake `http_client` (`AutoApprovedSlackMessageTest`), not with a mocked chatter
- **Weekly digest**: Scheduled summary of absences and birthdays
- **Status sync**: `slack:sync-statuses` (every 20 min) sets statuses for approved leave and public holidays; holiday statuses are tracked in `slack_holiday_status`; leave takes priority.
- **Private DMs**: The employee gets a DM when their request is decided with the Slack buttons or approved automatically. A decision made in the app sends no DM, only the email notification
- **Webhook endpoint**: `/api/slack/interactive-endpoint` handles button clicks
- **Verification**: Uses `SLACK_SIGNING_SECRET` to verify incoming requests; `RequestVerifier` rejects every request while it is empty

Environment variables required:
```
SLACK_DSN=
SLACK_SIGNING_SECRET=
SLACK_AR_APPROVE_CHANNEL_ID=
SLACK_AR_HR_DIGEST_CHANNEL_ID=
SLACK_ENABLED=true
```

Tests override environment values per case with `App\Tests\_fixtures\EnvOverride::run()`. `.env.test` sets `SLACK_DSN="null://null"`, so empty-DSN cases live in `EmptySlackDsnTest`. The integrations page checks only whether an admin token is stored (`SlackFacadeInterface::hasAdminToken()`), not its decrypted value.

## Slack Block Kit Structure

Slack notifications follow a consistent block structure:

```php
[
    // Header section
    ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => '✨ Weekly digest']],

    // Context section (metadata)
    ['type' => 'context', 'elements' => [...]],

    // Content sections (repeating pattern)
    ['type' => 'divider'],
    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '📆 | *Section Title*']],
    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $contentText]],
]
```

**Key patterns**:
- Each major section starts with a divider
- Section headers use emoji + bold title with mrkdwn format
- User names are always bold: `*FirstName LastName*`
- Use bullet character `‣` for list items with indentation
- Calculate years/age dynamically: `$currentYear - $startYear`
- Handle singular/plural: `1 === $years ? 'year' : 'years'`
