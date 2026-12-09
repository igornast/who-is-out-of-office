<?php

declare(strict_types=1);

namespace App\Module\OAuth\Command;

use App\Shared\Facade\OAuthFacadeInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[
    AsCommand(name: 'app:oauth:cleanup'),
    AsCronTask(expression: '15 3 * * *'),
]
class OAuthCleanupCommand
{
    public function __construct(private readonly OAuthFacadeInterface $oauthFacade)
    {
    }

    public function __invoke(): int
    {
        $this->oauthFacade->cleanupExpired();

        return Command::SUCCESS;
    }
}
