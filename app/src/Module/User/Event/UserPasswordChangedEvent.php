<?php

declare(strict_types=1);

namespace App\Module\User\Event;

class UserPasswordChangedEvent
{
    public function __construct(public readonly string $userId)
    {
    }
}
