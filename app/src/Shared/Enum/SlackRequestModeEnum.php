<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum SlackRequestModeEnum: string
{
    case Interactive = 'interactive';
    case Informational = 'informational';

    public static function fromStoredValue(mixed $value): self
    {
        if (!is_string($value)) {
            return self::Interactive;
        }

        return self::tryFrom($value) ?? self::Interactive;
    }
}
