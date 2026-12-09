<?php

declare(strict_types=1);

use App\Module\OAuth\OAuthFacade;
use App\Module\OAuth\Service\OAuthTokenGenerator;
use App\Module\OAuth\Service\PkceVerifier;
use App\Module\OAuth\UseCase\Command\RevokeTokenCommandHandler;
use App\Module\OAuth\UseCase\Query\ValidateAccessTokenQueryHandler;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\RefreshAccessTokenCommand;

function sensitiveParameterNames(ReflectionMethod|ReflectionClass $reflection): array
{
    $parameters = $reflection instanceof ReflectionClass ? $reflection->getConstructor()?->getParameters() : $reflection->getParameters();

    return array_values(array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        array_filter($parameters ?? [], static fn (ReflectionParameter $parameter): bool => [] !== $parameter->getAttributes(SensitiveParameter::class)),
    ));
}

it('marks raw OAuth secrets as sensitive parameters', function (): void {
    expect(sensitiveParameterNames(new ReflectionMethod(RevokeTokenCommandHandler::class, 'handle')))->toContain('rawToken')
        ->and(sensitiveParameterNames(new ReflectionMethod(ValidateAccessTokenQueryHandler::class, 'handle')))->toContain('rawToken')
        ->and(sensitiveParameterNames(new ReflectionMethod(OAuthFacade::class, 'revokeToken')))->toContain('rawToken')
        ->and(sensitiveParameterNames(new ReflectionMethod(OAuthFacade::class, 'validateAccessToken')))->toContain('rawToken')
        ->and(sensitiveParameterNames(new ReflectionMethod(OAuthFacadeInterface::class, 'revokeToken')))->toContain('rawToken')
        ->and(sensitiveParameterNames(new ReflectionMethod(OAuthFacadeInterface::class, 'validateAccessToken')))->toContain('rawToken')
        ->and(sensitiveParameterNames(new ReflectionClass(ExchangeAuthorizationCodeCommand::class)))->toContain('code', 'codeVerifier')
        ->and(sensitiveParameterNames(new ReflectionClass(RefreshAccessTokenCommand::class)))->toContain('refreshToken')
        ->and(sensitiveParameterNames(new ReflectionMethod(PkceVerifier::class, 'verify')))->toContain('verifier')
        ->and(sensitiveParameterNames(new ReflectionMethod(OAuthTokenGenerator::class, 'hash')))->toContain('raw');
});
