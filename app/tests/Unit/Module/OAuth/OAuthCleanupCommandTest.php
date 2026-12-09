<?php

declare(strict_types=1);

use App\Module\OAuth\Command\OAuthCleanupCommand;
use App\Shared\Facade\OAuthFacadeInterface;
use Symfony\Component\Console\Command\Command;

it('cleans up OAuth data and returns success', function (): void {
    $facade = mock(OAuthFacadeInterface::class);
    $facade->expects('cleanupExpired')->once()->andReturn(14);

    $command = new OAuthCleanupCommand($facade);

    expect($command())->toBe(Command::SUCCESS);
});
