<?php

declare(strict_types=1);

use App\Infrastructure\Security\EventListener\McpAccessGateListener;
use App\Shared\Facade\AppSettingsFacadeInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

dataset('MCP routes', [
    'mcp endpoint' => 'mcp_endpoint',
    'protected resource metadata' => 'mcp_protected_resource_metadata',
    'protected resource metadata root' => 'mcp_protected_resource_metadata_root',
    'OAuth metadata' => 'oauth_metadata',
    'OAuth authorization' => 'oauth_authorize',
    'OAuth token' => 'oauth_token',
    'OAuth revocation' => 'oauth_revoke',
]);

dataset('MCP method-not-allowed paths', [
    'MCP endpoint' => ['/mcp', true],
    'OAuth authorization' => ['/oauth/authorize', true],
    'OAuth token' => ['/oauth/token', true],
    'OAuth revocation' => ['/oauth/revoke', true],
    'OAuth metadata' => ['/.well-known/oauth-authorization-server', true],
    'protected resource metadata' => ['/.well-known/oauth-protected-resource', true],
    'protected resource metadata for MCP' => ['/.well-known/oauth-protected-resource/mcp', true],
    'app settings' => ['/app/settings', false],
    'OAuth root' => ['/oauth', false],
    'similar MCP path' => ['/mcpx', false],
    'Slack interactive endpoint' => ['/api/slack/interactive-endpoint', false],
]);

it('rejects protected routes when MCP access is disabled', function (string $route): void {
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->expects('isMcpEnabled')->andReturn(false);
    $event = new RequestEvent(mock(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    $event->getRequest()->attributes->set('_route', $route);

    (new McpAccessGateListener($settings))($event);
})->with('MCP routes')->throws(NotFoundHttpException::class);

it('allows protected routes when MCP access is enabled', function (string $route): void {
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->expects('isMcpEnabled')->andReturn(true);
    $event = new RequestEvent(mock(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    $event->getRequest()->attributes->set('_route', $route);

    (new McpAccessGateListener($settings))($event);

    expect($event->hasResponse())->toBeFalse();
})->with('MCP routes');

it('ignores routes outside MCP and OAuth', function (): void {
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->expects('isMcpEnabled')->never();
    $event = new RequestEvent(mock(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    $event->getRequest()->attributes->set('_route', 'app_dashboard');

    (new McpAccessGateListener($settings))($event);

    expect($event->hasResponse())->toBeFalse();
});

it('turns method-not-allowed into not-found for protected paths when access is disabled', function (): void {
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->expects('isMcpEnabled')->andReturn(false);
    $event = new ExceptionEvent(
        mock(HttpKernelInterface::class),
        Request::create('/oauth/token', 'GET'),
        HttpKernelInterface::MAIN_REQUEST,
        new MethodNotAllowedHttpException(['POST']),
    );

    (new McpAccessGateListener($settings))->onKernelException($event);

    expect($event->getThrowable())->toBeInstanceOf(NotFoundHttpException::class);
});

it('leaves method-not-allowed unchanged for protected paths when access is enabled', function (): void {
    $settings = mock(AppSettingsFacadeInterface::class);
    $settings->expects('isMcpEnabled')->andReturn(true);
    $exception = new MethodNotAllowedHttpException(['POST']);
    $event = new ExceptionEvent(
        mock(HttpKernelInterface::class),
        Request::create('/oauth/token', 'GET'),
        HttpKernelInterface::MAIN_REQUEST,
        $exception,
    );

    (new McpAccessGateListener($settings))->onKernelException($event);

    expect($event->getThrowable())->toBe($exception);
});

it('rewrites method-not-allowed only for protected paths when access is disabled', function (string $path, bool $protected): void {
    $settings = mock(AppSettingsFacadeInterface::class);
    if ($protected) {
        $settings->expects('isMcpEnabled')->andReturn(false);
    } else {
        $settings->expects('isMcpEnabled')->never();
    }
    $exception = new MethodNotAllowedHttpException(['POST']);
    $event = new ExceptionEvent(
        mock(HttpKernelInterface::class),
        Request::create($path, 'GET'),
        HttpKernelInterface::MAIN_REQUEST,
        $exception,
    );

    (new McpAccessGateListener($settings))->onKernelException($event);

    if ($protected) {
        expect($event->getThrowable())->toBeInstanceOf(NotFoundHttpException::class);
    } else {
        expect($event->getThrowable())->toBe($exception);
    }
})->with('MCP method-not-allowed paths');
