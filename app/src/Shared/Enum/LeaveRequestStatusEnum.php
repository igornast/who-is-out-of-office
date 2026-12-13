<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum LeaveRequestStatusEnum: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Withdrawn = 'withdrawn';

    public function labelKey(): string
    {
        return sprintf('leave_request.status.%s', $this->value);
    }

    /**
     * @return array<string, LeaveRequestStatusEnum>
     */
    public static function getChoices(): array
    {
        return [
            'Pending' => self::Pending,
            'Approved' => self::Approved,
            'Rejected' => self::Rejected,
            'Cancelled' => self::Cancelled,
            'Withdrawn' => self::Withdrawn,
        ];
    }
}
