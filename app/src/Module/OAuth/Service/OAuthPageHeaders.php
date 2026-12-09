<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use Symfony\Component\HttpFoundation\Response;

class OAuthPageHeaders
{
    public function add(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
