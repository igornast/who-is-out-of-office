<?php

declare(strict_types=1);

namespace App\Infrastructure\Security\EventListener;

use App\Module\User\Event\UserPasswordChangedEvent;
use App\Shared\Facade\OAuthFacadeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(UserPasswordChangedEvent::class)]
class RevokeOAuthGrantsOnPasswordChangeListener
{
    public function __construct(
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(UserPasswordChangedEvent $event): void
    {
        $count = $this->oauthFacade->revokeAllGrantsForUser($event->userId);
        $this->logger->info(sprintf('[OAUTH][REVOKE]: Revoked %d grants after password change.', $count), [
            'user_id' => $event->userId,
            'count' => $count,
        ]);
    }
}
