<?php

declare(strict_types=1);

namespace App\Module\Mcp\Server;

use App\Module\Mcp\Tool\McpToolInterface;
use Mcp\Server\Server;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

class McpServerFactory
{
    /** @param ServiceProviderInterface<object> $toolLocator */
    public function __construct(
        #[AutowireLocator('app.mcp_tool')]
        private readonly ServiceProviderInterface $toolLocator,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function create(): Server
    {
        $builder = Server::builder()
            ->setServerInfo(
                "Who's OOO",
                '1.0.0',
                description: $this->translator->trans('mcp.server.description', [], 'mcp'),
                title: $this->translator->trans('mcp.server.title', [], 'mcp'),
            )
            ->setInstructions($this->translator->trans('mcp.server.instructions', [], 'mcp'))
            ->setContainer($this->toolLocator)
            ->setLogger($this->logger);

        foreach (array_keys($this->toolLocator->getProvidedServices()) as $serviceId) {
            $tool = $this->toolLocator->get($serviceId);
            if (!$tool instanceof McpToolInterface) {
                continue;
            }
            $builder->addTool(
                [$tool::class, '__invoke'],
                name: $tool->name(),
                title: $this->translator->trans($tool->titleKey(), [], 'mcp'),
                description: $this->translator->trans($tool->descriptionKey(), [], 'mcp'),
                annotations: $tool->annotations(),
                inputSchema: $tool->inputSchema(),
            );
        }

        return $builder->build();
    }
}
