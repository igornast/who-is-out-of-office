<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum PasswordResetNoticeEnum: string
{
    public const string QUERY_PARAMETER = 'notice';

    case InvalidLink = 'invalid_link';

    public function translationKey(): string
    {
        return match ($this) {
            self::InvalidLink => 'password_reset.reset.error',
        };
    }
}
