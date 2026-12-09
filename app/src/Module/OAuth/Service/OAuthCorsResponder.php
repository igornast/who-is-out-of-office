<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use Symfony\Component\HttpFoundation\Response;

class OAuthCorsResponder
{
    public function preflight(): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT);
        $this->addHeaders($response);

        return $response;
    }

    public function addHeaders(Response $response, bool $noStore = true): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept, MCP-Protocol-Version');
        if ($noStore) {
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
