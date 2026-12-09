<?php

declare(strict_types=1);

use App\Infrastructure\OAuth\ClientMetadataDocumentFetcher;
use App\Infrastructure\OAuth\PublicIpPolicy;
use App\Tests\_fixtures\OAuth\FakeHostResolver;
use App\Module\OAuth\Exception\ClientMetadataFetchException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

function metadataFetcher(array $responses, ?FakeHostResolver $resolver = null, ?MockClock $clock = null, ?array &$requests = null, ?LoggerInterface $logger = null): ClientMetadataDocumentFetcher
{
    $clock ??= new MockClock(new DateTimeImmutable('2026-12-07 10:00:00'));
    $resolver ??= new FakeHostResolver($clock);
    $requests ??= [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $responses): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
        $response = $responses[$url] ?? new MockResponse('', ['http_code' => 404]);

        return $response instanceof MockResponse ? $response : new MockResponse(...$response);
    });

    return new ClientMetadataDocumentFetcher($httpClient, $resolver, new PublicIpPolicy(), $clock, $logger ?? new NullLogger());
}

function fetchException(string $url, array $responses = [], ?FakeHostResolver $resolver = null, ?MockClock $clock = null, ?array &$requests = null, ?LoggerInterface $logger = null): ClientMetadataFetchException
{
    try {
        metadataFetcher($responses, $resolver, $clock, $requests, $logger)->fetch($url);
    } catch (ClientMetadataFetchException $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected a metadata fetch exception.');
}

function metadataResponse(array $document = ['client_id' => 'https://claude.ai/m', 'client_name' => 'Claude', 'redirect_uris' => ['http://localhost/cb']], array $headers = [], int $status = 200): MockResponse
{
    return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => array_merge(['content-type' => 'application/json'], $headers)]);
}

it('fetches a JSON document over the pinned address', function (): void {
    $requests = [];
    $result = metadataFetcher(['https://claude.ai/m' => metadataResponse()], requests: $requests)->fetch('https://claude.ai/m');

    expect($result->document['client_name'])->toBe('Claude')
        ->and($requests[0]['method'])->toBe('GET')
        ->and($requests[0]['options']['resolve'])->toBe(['claude.ai' => '1.1.1.1'])
        ->and($requests[0]['options']['no_proxy'])->toBe('*')
        ->and($requests[0]['options']['max_redirects'])->toBe(0)
        ->and($requests[0]['options']['timeout'])->toBe(2.0)
        ->and($requests[0]['options']['max_duration'])->toBe(3.0)
        ->and($requests[0]['options']['headers'])->toBe(['Accept: application/json', 'Accept-Encoding: identity']);
});

it('refuses a host when any resolved address is private', function (): void {
    $resolver = new FakeHostResolver();
    $resolver->answer('claude.ai', ['1.1.1.1', '10.0.0.5']);
    $requests = [];
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse()], $resolver, requests: $requests);

    expect($exception->reason)->toBe('blocked_address')->and($exception->transient)->toBeFalse()->and($requests)->toBe([]);
});

it('refuses an IPv4-mapped loopback address', function (): void {
    $resolver = new FakeHostResolver();
    $resolver->answer('claude.ai', ['::ffff:127.0.0.1']);

    expect(fetchException('https://claude.ai/m', resolver: $resolver)->reason)->toBe('blocked_address');
});

it('fails transiently when the host does not resolve', function (): void {
    $resolver = new FakeHostResolver();
    $resolver->answer('claude.ai', []);
    $exception = fetchException('https://claude.ai/m', resolver: $resolver);

    expect($exception->reason)->toBe('dns')->and($exception->transient)->toBeTrue();
});

it('counts DNS time against the deadline', function (float $delay, float $duration): void {
    $clock = new MockClock(new DateTimeImmutable('2026-12-07 10:00:00'));
    $resolver = new FakeHostResolver($clock);
    $resolver->answer('claude.ai', ['1.1.1.1'], $delay);
    $requests = [];
    if ($delay >= 3.0) {
        expect(fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse()], $resolver, $clock, $requests)->reason)->toBe('deadline')->and($requests)->toBe([]);
    } else {
        metadataFetcher(['https://claude.ai/m' => metadataResponse()], $resolver, $clock, $requests)->fetch('https://claude.ai/m');
        expect($requests[0]['options']['max_duration'])->toBe($duration)->and($requests[0]['options']['timeout'])->toBe($duration);
    }
})->with([[1.0, 2.0], [2.5, 0.5], [3.0, 0.0]]);

it('rejects redirects', function (): void {
    $requests = [];
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse([], ['location' => 'https://other.example/m'], 302)], requests: $requests);

    expect($exception->reason)->toBe('redirect')->and($requests)->toHaveCount(1);
});

it('enforces the raw response byte cap', function (string $body, string $reason): void {
    $response = new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']]);
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => $response]);

    expect($exception->reason)->toBe($reason)->and($exception->transient)->toBeFalse();
})->with([
    [str_repeat('x', 5121), 'too_large'],
    [str_repeat('x', 5120), 'invalid_json'],
]);

it('rejects a declared Content-Length above the cap', function (): void {
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => new MockResponse(str_repeat('x', 5121), ['response_headers' => ['content-type' => 'application/json', 'content-length' => '5121']])]);

    expect($exception->reason)->toBe('too_large');
});

it('rejects a declared Content-Length above the cap before reading the body', function (): void {
    $response = Mockery::mock(ResponseInterface::class);
    $response->expects('getStatusCode')->once()->andReturn(200);
    $response->expects('getHeaders')->once()->with(false)->andReturn([
        'content-length' => ['6000'],
        'content-type' => ['application/json'],
    ]);
    $response->shouldNotReceive('getContent');

    $httpClient = Mockery::mock(HttpClientInterface::class);
    $httpClient->expects('request')->once()->with('GET', 'https://claude.ai/m', Mockery::type('array'))->andReturn($response);
    $fetcher = new ClientMetadataDocumentFetcher(
        $httpClient,
        new FakeHostResolver(),
        new PublicIpPolicy(),
        new MockClock(new DateTimeImmutable('2026-12-07 10:00:00')),
        new NullLogger(),
    );

    try {
        $fetcher->fetch('https://claude.ai/m');
    } catch (ClientMetadataFetchException $exception) {
        expect($exception->reason)->toBe('too_large')->and($exception->transient)->toBeFalse();

        return;
    }

    throw new RuntimeException('Expected a metadata fetch exception.');
});

it('rejects unsupported content encodings', function (string $encoding): void {
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse(headers: ['content-encoding' => $encoding])]);

    expect($exception->reason)->toBe('content_encoding');
})->with(['gzip', 'deflate', 'br']);

it('accepts content-encoding identity', function (): void {
    expect(metadataFetcher(['https://claude.ai/m' => metadataResponse(headers: ['content-encoding' => 'identity'])])->fetch('https://claude.ai/m')->document)->toBeArray();
});

it('rejects a gzip-encoded response before reading its large body', function (): void {
    $document = json_encode([
        'client_id' => 'https://claude.ai/m',
        'client_name' => str_repeat('client', 3334),
        'redirect_uris' => ['http://localhost/cb'],
    ], JSON_THROW_ON_ERROR);
    $response = new MockResponse(gzencode($document), ['response_headers' => [
        'content-type' => 'application/json',
        'content-encoding' => 'gzip',
    ]]);

    expect(fetchException('https://claude.ai/m', ['https://claude.ai/m' => $response])->reason)->toBe('content_encoding');
});

it('accepts JSON media types and rejects HTML', function (): void {
    expect(fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse(headers: ['content-type' => 'text/html'])])->reason)->toBe('content_type');
    expect(metadataFetcher(['https://claude.ai/m' => metadataResponse(headers: ['content-type' => 'application/oauth-client+json'])])->fetch('https://claude.ai/m')->document)->toBeArray();
});

it('accepts application JSON with media type parameters', function (): void {
    expect(metadataFetcher(['https://claude.ai/m' => metadataResponse(headers: ['content-type' => 'application/json; charset=utf-8'])])->fetch('https://claude.ai/m')->document)->toBeArray();
});

it('rejects structured JSON media types outside application', function (): void {
    expect(fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse(headers: ['content-type' => 'text/foo+json'])])->reason)->toBe('content_type');
});

it('rejects invalid JSON and non-object JSON', function (string $body): void {
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']])]);

    expect($exception->reason)->toBe('invalid_json');
})->with(['not-json', '[]', '"text"']);

it('classifies HTTP statuses', function (int $status, bool $transient): void {
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse(status: $status)]);

    expect($exception->reason)->toBe('status')->and($exception->transient)->toBe($transient);
})->with([[404, false], [401, false], [410, false], [429, true], [500, true], [503, true]]);

it('maps transport failures to a transient error', function (): void {
    $exception = fetchException('https://claude.ai/m', ['https://claude.ai/m' => new MockResponse('', ['error' => 'offline'])]);

    expect($exception->reason)->toBe('transport')->and($exception->transient)->toBeTrue();
});

it('maps a private peer rejected by the HTTP decorator to a transient error', function (): void {
    $clock = new MockClock(new DateTimeImmutable('2026-12-07 10:00:00'));
    $resolver = new FakeHostResolver($clock);
    $httpClient = new NoPrivateNetworkHttpClient(
        new MockHttpClient(static fn (): MockResponse => new MockResponse(
            json_encode(['client_id' => 'https://claude.ai/m'], JSON_THROW_ON_ERROR),
            ['response_headers' => ['content-type' => 'application/json'], 'primary_ip' => '10.0.0.1'],
        )),
    );
    $fetcher = new ClientMetadataDocumentFetcher($httpClient, $resolver, new PublicIpPolicy(), $clock, new NullLogger());

    try {
        $fetcher->fetch('https://claude.ai/m');
    } catch (ClientMetadataFetchException $exception) {
        expect($exception->reason)->toBe('transport')->and($exception->transient)->toBeTrue();

        return;
    }

    throw new RuntimeException('Expected a decorator transport failure.');
});

it('logs blocked and transient failures at error level with context', function (): void {
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->expects('error')->twice()->with('[OAUTH][CIMD] Metadata document fetch failed.', Mockery::on(static fn (array $context): bool => 'https://claude.ai/m' === $context['client_id'] && in_array($context['reason'], ['blocked_address', 'transport'], true)));

    $resolver = new FakeHostResolver();
    $resolver->answer('claude.ai', ['10.0.0.5']);
    fetchException('https://claude.ai/m', resolver: $resolver, logger: $logger);
    fetchException('https://claude.ai/m', ['https://claude.ai/m' => new MockResponse('', ['error' => 'offline'])], logger: $logger);
});

it('logs permanent document failures at info level with context', function (): void {
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->expects('info')->once()->with('[OAUTH][CIMD] Metadata document rejected.', Mockery::on(static fn (array $context): bool => 'https://claude.ai/m' === $context['client_id'] && 'content_type' === $context['reason']));

    fetchException('https://claude.ai/m', ['https://claude.ai/m' => metadataResponse(headers: ['content-type' => 'text/html'])], logger: $logger);
});

it('clamps metadata cache TTL from response headers', function (array $headers, int $ttl): void {
    $result = metadataFetcher(['https://claude.ai/m' => metadataResponse(headers: $headers)])->fetch('https://claude.ai/m');

    expect($result->cacheTtlSeconds)->toBe($ttl);
})->with([
    [[], 3600],
    [['cache-control' => 'max-age=10'], 60],
    [['cache-control' => 'max-age=600'], 600],
    [['cache-control' => 'max-age=999999'], 86400],
    [['cache-control' => 'max-age=600', 'age' => '100'], 500],
    [['cache-control' => 'max-age=600', 'age' => '600'], 0],
    [['cache-control' => 'max-age=600', 'age' => '700'], 0],
    [['cache-control' => 'max-age=600', 'age' => 'abc'], 600],
    [['cache-control' => 'no-store'], 0],
    [['cache-control' => 'no-cache, max-age=600'], 0],
    [['cache-control' => 'max-age=abc'], 3600],
]);
