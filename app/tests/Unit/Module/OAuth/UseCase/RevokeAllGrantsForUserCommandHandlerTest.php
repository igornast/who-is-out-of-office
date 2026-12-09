<?php

declare(strict_types=1);

use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Module\OAuth\UseCase\Command\RevokeAllGrantsForUserCommandHandler;

it('deletes all grants for a user and returns the count', function (): void {
    $grants = mock(OAuthGrantRepositoryInterface::class);
    $grants->expects('deleteAllForUser')->with('user')->andReturn(2);

    expect((new RevokeAllGrantsForUserCommandHandler($grants))->handle('user'))->toBe(2);
});
