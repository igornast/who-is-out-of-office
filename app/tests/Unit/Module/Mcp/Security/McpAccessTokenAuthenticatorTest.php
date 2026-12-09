<?php

declare(strict_types=1);

use App\Module\Mcp\DTO\McpPrincipalDTO;
use App\Module\Mcp\Security\McpAccessTokenAuthenticator;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Facade\OAuthFacadeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

function mcpAuthenticatorMetadata(): OAuthServerMetadataDTO
{
    return new OAuthServerMetadataDTO(
        'https://whoisooo.test',
        'https://whoisooo.test/mcp',
        'https://whoisooo.test/oauth/authorize',
        'https://whoisooo.test/oauth/token',
        'https://whoisooo.test/oauth/revoke',
        'https://whoisooo.test/.well-known/oauth-protected-resource/mcp',
        'whoisooo.test',
        ['leave:read', 'leave:write'],
        ['leave:read', 'leave:write'],
    );
}

function mcpAuthenticatorToken(): OAuthAccessTokenDTO
{
    return new OAuthAccessTokenDTO('grant', 'user', 'owner@example.com', 'client', 'https://whoisooo.test/mcp', [OAuthScopeEnum::LeaveRead], new DateTimeImmutable('+1 minute'));
}

it('supports Bearer only and ignores a query-string token', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $authenticator = new McpAccessTokenAuthenticator($facade, new NullLogger());

    expect($authenticator->supports(Request::create('/mcp', 'POST', ['access_token' => 'query'])))->toBeFalse()
        ->and($authenticator->supports(Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Basic abc'])))->toBeFalse()
        ->and($authenticator->supports(Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer abc'])))->toBeTrue();
});

it('builds a passport for the owner email', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('validateAccessToken')->with('raw')->andReturn(mcpAuthenticatorToken());
    $authenticator = new McpAccessTokenAuthenticator($facade, new NullLogger());

    $passport = $authenticator->authenticate(Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer raw']));

    expect($passport)->toBeInstanceOf(SelfValidatingPassport::class)
        ->and($passport->getBadge(UserBadge::class)?->getUserIdentifier())->toBe('owner@example.com')
        ->and($passport->getAttribute('mcp_principal'))->toBeInstanceOf(McpPrincipalDTO::class);
});

it('fails when the access token is unknown', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('validateAccessToken')->with('raw')->andReturnNull();
    $authenticator = new McpAccessTokenAuthenticator($facade, new NullLogger());

    expect(fn () => $authenticator->authenticate(Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer raw'])))
        ->toThrow(AuthenticationException::class);
});

it('includes resource metadata and the facade scopes in the challenge', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('getServerMetadata')->andReturn(mcpAuthenticatorMetadata());
    $response = new McpAccessTokenAuthenticator($facade, new NullLogger())->start(Request::create('/mcp'));

    expect($response->getStatusCode())->toBe(401)
        ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer resource_metadata="https://whoisooo.test/.well-known/oauth-protected-resource/mcp", scope="leave:read leave:write"');
});

it('adds invalid_token to the challenge on authentication failure', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('getServerMetadata')->andReturn(mcpAuthenticatorMetadata());
    $response = new McpAccessTokenAuthenticator($facade, new NullLogger())->onAuthenticationFailure(Request::create('/mcp'), new AuthenticationException());

    expect($response?->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"');
});

it('exposes the challenge header to CORS clients', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('getServerMetadata')->andReturn(mcpAuthenticatorMetadata());
    $response = new McpAccessTokenAuthenticator($facade, new NullLogger())->start(Request::create('/mcp'));

    expect($response->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate');
});

it('answers 503 when OAuth metadata is unavailable', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('getServerMetadata')->andThrow(new OAuthServerMisconfiguredException());
    $logger = mock(LoggerInterface::class);
    $logger->expects('error')->once()->withArgs(fn (string $message, array $context): bool => str_starts_with($message, '[OAUTH][CONFIG]: ') && isset($context['exception']));

    $response = new McpAccessTokenAuthenticator($facade, $logger)->start(Request::create('/mcp'));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate');
});

it('rejects passports without an MCP principal when creating a token', function (): void {
    $user = new InMemoryUser('owner@example.com', null, ['ROLE_USER']);
    $passport = new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));

    expect(fn () => (new McpAccessTokenAuthenticator(mock(OAuthFacadeInterface::class), new NullLogger()))->createToken($passport, 'mcp'))
        ->toThrow(LogicException::class, 'MCP principal is not available.');
});
