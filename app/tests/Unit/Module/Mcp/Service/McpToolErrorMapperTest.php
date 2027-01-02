<?php

declare(strict_types=1);

use App\Module\Mcp\Service\McpToolErrorMapper;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Shared\Exception\InsufficientLeaveBalanceException;
use App\Shared\Exception\LeaveRequestSubmissionRejectedException;
use App\Shared\Exception\LeaveRequestWithdrawalRejectedException;
use Mcp\Server\Exception\ToolCallException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

it('maps every expected tool error with its exact translation arguments', function (
    Throwable $exception,
    string $key,
    array $parameters,
    string $domain,
    string $message,
): void {
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->once()->with($key, $parameters, $domain)->andReturn($message);
    $mapper = new McpToolErrorMapper($translator, new NullLogger(), new MockClock(new DateTimeImmutable('2026-06-15')));

    $mapped = $mapper->toToolCallException($exception);

    expect($mapped)->toBeInstanceOf(ToolCallException::class)
        ->and($mapped->getMessage())->toBe($message);
})->with([
    'unknown leave type' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::UnknownLeaveType), 'leave_request.validation.unknown_leave_type', [], 'validators', 'unknown'],
    'invalid date range' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::InvalidDateRange), 'leave_request.validation.invalid_date_range', [], 'validators', 'range'],
    'outside date window' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::OutsideDateWindow), 'leave_request.validation.outside_date_window', ['%from%' => '2025-01-01', '%to%' => '2027-12-31'], 'validators', 'window'],
    'minimum notice' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::MinNotice, 3), 'leave_request.validation.min_notice', ['%days%' => 3], 'validators', 'notice'],
    'maximum consecutive days' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::MaxConsecutiveDays, 5), 'leave_request.validation.max_consecutive_days', ['%days%' => 5], 'validators', 'consecutive'],
    'no workdays' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::NoWorkdays), 'leave_request.validation.no_workdays', [], 'validators', 'workdays'],
    'submission insufficient balance' => [new LeaveRequestSubmissionRejectedException(LeaveRequestSubmissionViolationEnum::InsufficientBalance), LeaveRequestSubmissionViolationEnum::InsufficientBalance->messageKey(), [], 'validators', 'balance'],
    'insufficient balance' => [new InsufficientLeaveBalanceException(), 'leave_request.validation.insufficient_balance', [], 'validators', 'balance'],
    'withdrawal not found' => [new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotFound), 'mcp.error.leave_request_not_found', [], 'mcp', 'not found'],
    'withdrawal not owner' => [new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotOwner), 'mcp.error.leave_request_not_found', [], 'mcp', 'not found'],
    'withdrawal not withdrawable' => [new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::NotWithdrawable), 'mcp.error.not_withdrawable', [], 'mcp', 'not withdrawable'],
    'withdrawal already started' => [new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::AlreadyStarted), 'mcp.error.already_started', [], 'mcp', 'already started'],
    'withdrawal status changed' => [new LeaveRequestWithdrawalRejectedException(LeaveRequestWithdrawalViolationEnum::StatusChanged), 'mcp.error.status_changed', [], 'mcp', 'status changed'],
]);

it('logs and rethrows unexpected errors', function (): void {
    $error = new RuntimeException('unexpected');
    $logger = mock(LoggerInterface::class);
    $logger->expects('error')->once()->with('[MCP][TOOL]: Unexpected tool error.', ['exception' => RuntimeException::class, 'message' => 'unexpected']);
    $mapper = new McpToolErrorMapper(mock(TranslatorInterface::class), $logger, new MockClock(new DateTimeImmutable('2026-06-15')));

    expect(fn () => $mapper->toToolCallException($error))->toThrow(RuntimeException::class, 'unexpected');
});
