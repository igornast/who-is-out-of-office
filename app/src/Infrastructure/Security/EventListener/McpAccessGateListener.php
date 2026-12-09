<?php

declare(strict_types=1);

namespace App\Infrastructure\Security\EventListener;

use App\Shared\Facade\AppSettingsFacadeInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::REQUEST, priority: 9)]
class McpAccessGateListener
{
    private const PROTECTED_PATH_PATTERN = '~^/(?:mcp|oauth/(?:authorize|token|revoke)|\\.well-known/oauth-(?:authorization-server|protected-resource)(?:/.*)?)$~';

    private const PROTECTED_ROUTES = [
        'mcp_endpoint',
        'mcp_protected_resource_metadata',
        'mcp_protected_resource_metadata_root',
        'oauth_metadata',
        'oauth_authorize',
        'oauth_token',
        'oauth_revoke',
    ];

    public function __construct(
        private readonly AppSettingsFacadeInterface $appSettingsFacade,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        if (!is_string($route) || !in_array($route, self::PROTECTED_ROUTES, true)) {
            return;
        }

        if (!$this->appSettingsFacade->isMcpEnabled()) {
            throw new NotFoundHttpException();
        }
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 100)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()
            || !$event->getThrowable() instanceof MethodNotAllowedHttpException
            || !preg_match(self::PROTECTED_PATH_PATTERN, $event->getRequest()->getPathInfo())
            || $this->appSettingsFacade->isMcpEnabled()
        ) {
            return;
        }

        $event->setThrowable(new NotFoundHttpException(previous: $event->getThrowable()));
    }
}
