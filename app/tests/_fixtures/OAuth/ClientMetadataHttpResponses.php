<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\OAuth;

use Symfony\Component\HttpClient\Response\MockResponse;

class ClientMetadataHttpResponses
{
    /** @var array<string, MockResponse> */
    private array $responses = [];
    /** @var list<array{method: string, url: string, options: array}> */
    private array $recordedRequests = [];

    public function respond(string $url, MockResponse $response): void
    {
        $this->responses[$url] = $response;
    }

    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $this->recordedRequests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return $this->responses[$url] ?? new MockResponse('', ['http_code' => 404]);
    }

    /** @return list<array{method: string, url: string, options: array}> */
    public function requests(): array
    {
        return $this->recordedRequests;
    }
}
