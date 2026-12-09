<?php

declare(strict_types=1);

use App\Module\OAuth\OAuthFacade;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\UseCase\Command\CleanupExpiredOAuthDataCommandHandler;
use App\Module\OAuth\UseCase\Command\ExchangeAuthorizationCodeCommandHandler;
use App\Module\OAuth\UseCase\Command\IssueAuthorizationCodeCommandHandler;
use App\Module\OAuth\UseCase\Command\RefreshAccessTokenCommandHandler;
use App\Module\OAuth\UseCase\Command\RevokeAllGrantsForUserCommandHandler;
use App\Module\OAuth\UseCase\Command\RevokeGrantCommandHandler;
use App\Module\OAuth\UseCase\Command\RevokeTokenCommandHandler;
use App\Module\OAuth\UseCase\Query\GetServerMetadataQueryHandler;
use App\Module\OAuth\UseCase\Query\GetUserGrantsQueryHandler;
use App\Module\OAuth\UseCase\Query\ValidateAccessTokenQueryHandler;
use App\Shared\DTO\OAuth\OAuthServerMetadataDTO;

function oauthFacadeHandlers(): array
{
    return [
        mock(GetServerMetadataQueryHandler::class),
        mock(IssueAuthorizationCodeCommandHandler::class),
        mock(ExchangeAuthorizationCodeCommandHandler::class),
        mock(RefreshAccessTokenCommandHandler::class),
        mock(RevokeTokenCommandHandler::class),
        mock(RevokeGrantCommandHandler::class),
        mock(RevokeAllGrantsForUserCommandHandler::class),
        mock(ValidateAccessTokenQueryHandler::class),
        mock(GetUserGrantsQueryHandler::class),
        mock(CleanupExpiredOAuthDataCommandHandler::class),
    ];
}

it('delegates server metadata and usability to their handlers', function (): void {
    $handlers = oauthFacadeHandlers();
    $metadata = new OAuthServerMetadataDTO('issuer', 'resource', 'authorize', 'token', 'revoke', 'protected', 'host', ['leave:read'], ['leave:read']);
    $handlers[0]->expects('handle')->once()->andReturn($metadata);
    $config = mock(OAuthServerConfig::class);
    $config->expects('assertUsable')->once();
    $facade = new OAuthFacade($config, ...$handlers);

    $facade->assertServerUsable();

    expect($facade->getServerMetadata())->toBe($metadata);
});

it('delegates OAuth cleanup to its handler', function (): void {
    $handlers = oauthFacadeHandlers();
    $handlers[9]->expects('handle')->once()->andReturn(14);
    $facade = new OAuthFacade(new OAuthServerConfig('https://whoisooo.test', 'prod'), ...$handlers);

    expect($facade->cleanupExpired())->toBe(14);
});

it('requires the post-registration OAuth handlers as constructor dependencies', function (): void {
    expect((new ReflectionClass(OAuthFacade::class))->getConstructor()?->getNumberOfRequiredParameters())->toBe(11);
});
