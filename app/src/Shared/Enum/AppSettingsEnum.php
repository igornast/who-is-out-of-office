<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum AppSettingsEnum: string
{
    case AUTO_APPROVE = 'leave_request.auto_approve';
    case AUTO_APPROVE_DELAY = 'leave_request.auto_approve_delay';
    case DEFAULT_ANNUAL_ALLOWANCE = 'leave_request.default_annual_allowance';
    case MIN_NOTICE_DAYS = 'leave_request.min_notice_days';
    case MAX_CONSECUTIVE_DAYS = 'leave_request.max_consecutive_days';
    case SKIP_WEEKEND_HOLIDAYS = 'notification.skip_weekend_holidays';
    case MCP_ENABLED = 'mcp.enabled';
    case SLACK_STATUS_SYNC_ENABLED = 'slack.status_sync_enabled';
    case SLACK_REQUEST_MODE = 'slack.request_mode';
    case WEEKLY_DIGEST_DAY = 'slack.weekly_digest_day';
    case WEEKLY_DIGEST_TIME = 'slack.weekly_digest_time';
    case WEEKLY_DIGEST_TIMEZONE = 'slack.weekly_digest_timezone';
    case ORGANIZATION_NAME = 'organization.name';
}
