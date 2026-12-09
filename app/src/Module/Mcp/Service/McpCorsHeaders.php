<?php

declare(strict_types=1);

namespace App\Module\Mcp\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class McpCorsHeaders
{
    public const EXPOSE_HEADERS = 'WWW-Authenticate, Mcp-Session-Id, MCP-Protocol-Version, Retry-After';

    public function add(Request $request, Response $response): Response
    {
        $response->headers->set('Vary', 'Origin');
        $origin = $request->headers->get('Origin');
        if (is_string($origin) && $this->normalize($origin) === $this->normalize($request->getSchemeAndHttpHost())) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }

        return $response;
    }

    private function normalize(string $origin): string
    {
        $origin = rtrim(strtolower($origin), '/');

        return preg_replace(['#^(https://.+):443$#', '#^(http://.+):80$#'], '$1', $origin) ?? $origin;
    }
}
