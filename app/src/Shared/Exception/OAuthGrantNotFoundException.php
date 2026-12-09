<?php

declare(strict_types=1);

namespace App\Shared\Exception;

class OAuthGrantNotFoundException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Grant not found.');
    }
}
