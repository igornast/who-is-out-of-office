<?php

declare(strict_types=1);

namespace App\Module\Mcp\Service;

use App\Shared\Service\LeaveRequestSubmissionDateWindow;
use Psr\Clock\ClockInterface;

class McpDateParser
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function parse(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (is_array($errors) && (0 < $errors['warning_count'] || 0 < $errors['error_count'])) || $date->format('Y-m-d') !== $value) {
            return null;
        }

        $bounds = LeaveRequestSubmissionDateWindow::bounds($this->clock);
        if ($date < $bounds['from'] || $date > $bounds['to']) {
            return null;
        }

        return $date;
    }

    /** @return array{from: \DateTimeImmutable, to: \DateTimeImmutable} */
    public function bounds(): array
    {
        return LeaveRequestSubmissionDateWindow::bounds($this->clock);
    }
}
