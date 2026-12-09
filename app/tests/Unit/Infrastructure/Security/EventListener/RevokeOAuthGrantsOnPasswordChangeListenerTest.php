<?php

declare(strict_types=1);

use App\Infrastructure\Security\EventListener\RevokeOAuthGrantsOnPasswordChangeListener;
use App\Module\User\Event\UserPasswordChangedEvent;
use App\Shared\Facade\OAuthFacadeInterface;
use Psr\Log\LoggerInterface;

beforeEach(function (): void {
    $this->oauthFacade = mock(OAuthFacadeInterface::class);
    $this->logger = mock(LoggerInterface::class);
    $this->listener = new RevokeOAuthGrantsOnPasswordChangeListener($this->oauthFacade, $this->logger);
});

it('revokes every grant for the changed user and logs the count', function (): void {
    $this->oauthFacade->expects('revokeAllGrantsForUser')->once()->with('user-1')->andReturn(3);
    $this->logger->expects('info')->once()->with('[OAUTH][REVOKE]: Revoked 3 grants after password change.', [
        'user_id' => 'user-1',
        'count' => 3,
    ]);

    ($this->listener)(new UserPasswordChangedEvent('user-1'));
});
