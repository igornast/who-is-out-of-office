<?php

declare(strict_types=1);

use App\Module\OAuth\ClientMetadataDocumentFetcherInterface;
use App\Module\OAuth\DTO\ClientMetadataDocumentDTO;
use App\Module\OAuth\DTO\ValidatedClientMetadataDTO;
use App\Module\OAuth\Exception\ClientMetadataFetchException;
use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Service\ClientIdUrlValidator;
use App\Module\OAuth\Service\ClientMetadataDocumentValidator;
use App\Module\OAuth\Service\OAuthClientResolver;
use App\Module\OAuth\Service\StaticClientRegistry;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\Cache\CacheInterface;

function oauthClientResolver(
    ?StaticClientRegistry $registry = null,
    ?ClientIdUrlValidator $urlValidator = null,
    ?ClientMetadataDocumentFetcherInterface $fetcher = null,
    ?ClientMetadataDocumentValidator $documentValidator = null,
    ?CacheInterface $cache = null,
    ?RateLimiterFactoryInterface $limiter = null,
    ?LoggerInterface $logger = null,
): array {
    $registry ??= mock(StaticClientRegistry::class);
    $urlValidator ??= mock(ClientIdUrlValidator::class);
    $fetcher ??= mock(ClientMetadataDocumentFetcherInterface::class);
    $documentValidator ??= mock(ClientMetadataDocumentValidator::class);
    $cache ??= new ArrayAdapter();
    $limiter ??= new RateLimiterFactory([
        'id' => 'oauth_client_metadata_fetch_test',
        'policy' => 'sliding_window',
        'limit' => 10,
        'interval' => '10 minutes',
    ], new InMemoryStorage());

    return [new OAuthClientResolver($registry, $urlValidator, $fetcher, $documentValidator, $cache, $limiter, $logger ?? new NullLogger()), $fetcher, $documentValidator, $urlValidator];
}

function oauthClientMetadataDocument(string $clientId, int $ttl = 300): ClientMetadataDocumentDTO
{
    return new ClientMetadataDocumentDTO([
        'client_id' => $clientId,
        'client_name' => 'Claude Code',
        'redirect_uris' => ['http://localhost/callback'],
    ], $ttl);
}

it('returns a static client without fetching', function (): void {
    $registry = mock(StaticClientRegistry::class);
    $registry->expects('find')->with('static-client')->andReturn(new ValidatedClientMetadataDTO('Static', ['https://client.example/cb']));
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->shouldNotReceive('fetch');
    [$resolver] = oauthClientResolver(registry: $registry, fetcher: $fetcher);

    expect($resolver->resolve('static-client', 'user'))->toEqual(new ValidatedClientMetadataDTO('Static', ['https://client.example/cb']));
});

it('rejects a client_id that is neither static nor a metadata URL without fetching', function (): void {
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->expects('isMetadataDocumentUrl')->with('https://claude.ai:8443/x')->andReturnFalse();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->shouldNotReceive('fetch');
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher);

    expect(fn (): ValidatedClientMetadataDTO => $resolver->resolve('https://claude.ai:8443/x', 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'invalid_client' === $exception->error && false === $exception->redirectable);
});

it('fetches, validates and caches a metadata document', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->once()->with($clientId)->andReturn(oauthClientMetadataDocument($clientId));
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->expects('validate')->once()->with(Mockery::type('array'), $clientId)->andReturn(new ValidatedClientMetadataDTO('Claude Code', ['http://localhost/callback']));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator);

    $first = $resolver->resolve($clientId, 'user');
    $second = $resolver->resolve($clientId, 'user');

    expect($first->clientName)->toBe('Claude Code')
        ->and($first->documentHost)->toBe('claude.ai')
        ->and($second->documentHost)->toBe('claude.ai');
});

it('does not cache a document with TTL zero', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->twice()->with($clientId)->andReturn(oauthClientMetadataDocument($clientId, 0));
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->allows('validate')->andReturn(new ValidatedClientMetadataDTO('Claude Code', ['http://localhost/callback']));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator);

    $resolver->resolve($clientId, 'user');
    $resolver->resolve($clientId, 'user');
});

it('does not cache an invalid document', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->twice()->with($clientId)->andReturn(oauthClientMetadataDocument($clientId));
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->expects('validate')->twice()->andThrow(new OAuthErrorException('invalid_client', 'Invalid client metadata.'));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator);

    expect(fn () => $resolver->resolve($clientId, 'user'))->toThrow(OAuthErrorException::class);
    expect(fn () => $resolver->resolve($clientId, 'user'))->toThrow(OAuthErrorException::class);
});

it('logs invalid metadata documents at info before rethrowing', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->once()->andReturn(oauthClientMetadataDocument($clientId));
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->expects('validate')->once()->andThrow(new OAuthErrorException('invalid_client', 'Invalid client metadata.'));
    $logger = mock(LoggerInterface::class);
    $logger->expects('info')->once()->withArgs(static fn (string $message, array $context): bool => str_contains($message, '[OAUTH][CIMD]') && $context === ['client_id' => $clientId, 'reason' => 'invalid_document']);
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator, logger: $logger);

    expect(fn () => $resolver->resolve($clientId, 'user'))->toThrow(OAuthErrorException::class);
});

it('does not log metadata fetch failures at error', function (bool $transient, string $error, int $status): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->once()->andThrow(new ClientMetadataFetchException('status', $transient));
    $logger = mock(LoggerInterface::class);
    $logger->shouldNotReceive('error');
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, logger: $logger);

    try {
        $resolver->resolve($clientId, 'user');
    } catch (OAuthErrorException $exception) {
        expect($exception->error)->toBe($error)
            ->and($exception->httpStatus)->toBe($status)
            ->and($exception->redirectable)->toBeFalse();

        return;
    }

    throw new RuntimeException('Expected an OAuth error.');
})->with([[false, 'invalid_client', 400], [true, 'temporarily_unavailable', 503]]);

it('maps transient and permanent fetch failures to OAuth errors', function (bool $transient, string $error, int $status): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->once()->andThrow(new ClientMetadataFetchException('status', $transient));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher);

    try {
        $resolver->resolve($clientId, 'user');
    } catch (OAuthErrorException $exception) {
        expect($exception->error)->toBe($error)
            ->and($exception->httpStatus)->toBe($status)
            ->and($exception->redirectable)->toBeFalse();

        return;
    }

    throw new RuntimeException('Expected an OAuth error.');
})->with([[true, 'temporarily_unavailable', 503], [false, 'invalid_client', 400]]);

it('does not consume the limiter on a cache hit', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->once()->andReturn(oauthClientMetadataDocument($clientId));
    $limiter = mock(RateLimiterFactoryInterface::class);
    $bucket = mock(LimiterInterface::class);
    $bucket->expects('consume')->once()->andReturn(new RateLimit(1, new DateTimeImmutable('+1 minute'), true, 10));
    $limiter->expects('create')->once()->with('user')->andReturn($bucket);
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->allows('validate')->andReturn(new ValidatedClientMetadataDTO('Claude Code', ['http://localhost/callback']));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator, limiter: $limiter);

    $resolver->resolve($clientId, 'user');
    $resolver->resolve($clientId, 'user');
});

it('returns a 429 temporarily unavailable error after ten fetches for one key', function (): void {
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->allows('fetch')->andReturnUsing(static fn (string $clientId): ClientMetadataDocumentDTO => oauthClientMetadataDocument($clientId));
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->allows('validate')->andReturnUsing(static fn (array $document): ValidatedClientMetadataDTO => new ValidatedClientMetadataDTO('Claude Code', ['http://localhost/callback']));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator);

    for ($index = 0; $index < 10; ++$index) {
        $resolver->resolve(sprintf('https://claude.ai/oauth/%d', $index), 'user');
    }

    expect(fn () => $resolver->resolve('https://claude.ai/oauth/10', 'user'))
        ->toThrow(fn (OAuthErrorException $exception): bool => 'temporarily_unavailable' === $exception->error && 429 === $exception->httpStatus && false === $exception->redirectable);
    expect($resolver->resolve('https://claude.ai/oauth/10', 'other')->clientName)->toBe('Claude Code');
});

it('uses a zero beta to disable early expiration', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $cache = mock(CacheInterface::class);
    $cache->expects('get')->once()->with('cimd.'.hash('sha256', $clientId), Mockery::type(Closure::class), 0.0)->andReturn(new ValidatedClientMetadataDTO('Claude Code', ['http://localhost/callback']));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, cache: $cache);

    $resolver->resolve($clientId, 'user');
});

it('keeps serving an entry until it expires and fetches again afterwards', function (): void {
    $clientId = 'https://claude.ai/oauth/client-metadata';
    $clock = new MockClock(new DateTimeImmutable('2026-12-07 10:00:00'));
    $cache = new ArrayAdapter(clock: $clock);
    $registry = mock(StaticClientRegistry::class);
    $registry->allows('find')->andReturnNull();
    $urlValidator = mock(ClientIdUrlValidator::class);
    $urlValidator->allows('isMetadataDocumentUrl')->andReturnTrue();
    $fetcher = mock(ClientMetadataDocumentFetcherInterface::class);
    $fetcher->expects('fetch')->twice()->andReturn(oauthClientMetadataDocument($clientId, 60));
    $documentValidator = mock(ClientMetadataDocumentValidator::class);
    $documentValidator->allows('validate')->andReturn(new ValidatedClientMetadataDTO('Claude Code', ['http://localhost/callback']));
    [$resolver] = oauthClientResolver(registry: $registry, urlValidator: $urlValidator, fetcher: $fetcher, documentValidator: $documentValidator, cache: $cache);

    $resolver->resolve($clientId, 'user');
    $clock->sleep(59);
    $resolver->resolve($clientId, 'user');
    $clock->sleep(2);
    $resolver->resolve($clientId, 'user');
});
