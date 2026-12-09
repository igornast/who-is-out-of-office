<?php

declare(strict_types=1);

namespace App\Shared\Exception;

class OAuthServerMisconfiguredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('OAuth server configuration is not usable.');
    }
}
