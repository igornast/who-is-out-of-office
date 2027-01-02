<?php

declare(strict_types=1);

namespace App\Module\Mcp\Service;

use App\Shared\Enum\LeaveRequestWithdrawalViolationEnum;
use App\Shared\Enum\LeaveRequestSubmissionViolationEnum;
use App\Shared\Exception\InsufficientLeaveBalanceException;
use App\Shared\Exception\LeaveRequestSubmissionRejectedException;
use App\Shared\Exception\LeaveRequestWithdrawalRejectedException;
use App\Shared\Service\LeaveRequestSubmissionDateWindow;
use Mcp\Server\Exception\ToolCallException;
use Psr\Log\LoggerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class McpToolErrorMapper
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function toToolCallException(\Throwable $exception): ToolCallException
    {
        if ($exception instanceof LeaveRequestSubmissionRejectedException) {
            $parameters = [];
            if (LeaveRequestSubmissionViolationEnum::OutsideDateWindow === $exception->violation) {
                $bounds = LeaveRequestSubmissionDateWindow::bounds($this->clock);
                $parameters['%from%'] = $bounds['from']->format('Y-m-d');
                $parameters['%to%'] = $bounds['to']->format('Y-m-d');
            } elseif (null !== $exception->limit) {
                $parameters['%days%'] = $exception->limit;
            }

            return new ToolCallException($this->translator->trans($exception->violation->messageKey(), $parameters, 'validators'));
        }

        if ($exception instanceof InsufficientLeaveBalanceException) {
            return new ToolCallException($this->translator->trans('leave_request.validation.insufficient_balance', [], 'validators'));
        }

        if ($exception instanceof LeaveRequestWithdrawalRejectedException) {
            $key = match ($exception->violation) {
                LeaveRequestWithdrawalViolationEnum::NotFound, LeaveRequestWithdrawalViolationEnum::NotOwner => 'mcp.error.leave_request_not_found',
                LeaveRequestWithdrawalViolationEnum::NotWithdrawable => 'mcp.error.not_withdrawable',
                LeaveRequestWithdrawalViolationEnum::AlreadyStarted => 'mcp.error.already_started',
                LeaveRequestWithdrawalViolationEnum::StatusChanged => 'mcp.error.status_changed',
            };

            return new ToolCallException($this->translator->trans($key, [], 'mcp'));
        }

        $this->logger->error('[MCP][TOOL]: Unexpected tool error.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);
        throw $exception;
    }
}
