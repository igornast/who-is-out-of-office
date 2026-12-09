<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\Exception;

class SlackNotificationPersistenceException extends \RuntimeException
{
    public function __construct(\Throwable $previous)
    {
        parent::__construct($previous->getMessage(), (int) $previous->getCode(), $previous);
    }
}
