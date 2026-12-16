<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum LoginNoticeEnum: string
{
    public const string QUERY_PARAMETER = 'notice';

    case InvalidInvitation = 'invalid_invitation';

    public function translationKey(): string
    {
        return match ($this) {
            self::InvalidInvitation => 'invitation.invalid_link',
        };
    }
}
