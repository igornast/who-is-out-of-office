<?php

declare(strict_types=1);

use App\Module\OAuth\Controller\OAuthTokenController;
use App\Module\OAuth\Service\OAuthCorsResponder;
use App\Module\OAuth\Service\OAuthRequestParameters;
use App\Shared\Facade\OAuthFacadeInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

it('turns a concurrent grant uniqueness failure into invalid_grant', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('assertServerUsable');
    $driverException = new class ('duplicate grant', 1062) extends Exception implements Doctrine\DBAL\Driver\Exception {
        public function getSQLState(): ?string
        {
            return '23000';
        }
    };
    $facade->expects('exchangeAuthorizationCode')->andThrow(new UniqueConstraintViolationException($driverException, null));
    $limiter = mock(RateLimiterFactoryInterface::class);
    $bucket = mock(Symfony\Component\RateLimiter\LimiterInterface::class);
    $bucket->expects('consume')->andReturn(new RateLimit(60, new DateTimeImmutable('+1 minute'), true, 60));
    $limiter->expects('create')->andReturn($bucket);
    $controller = new OAuthTokenController($facade, new OAuthCorsResponder(), new OAuthRequestParameters(), new NullLogger(), $limiter);

    $response = $controller(Request::create('/oauth/token', 'POST', [
        'grant_type' => 'authorization_code',
        'client_id' => 'client',
        'code' => 'code',
        'redirect_uri' => 'https://client.example/callback',
        'code_verifier' => str_repeat('v', 43),
    ]));

    expect($response->getStatusCode())->toBe(400)
        ->and(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['error'])->toBe('invalid_grant')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});
