<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Shared\Facade\UserFacadeInterface;

class OAuthUserEligibility
{
    public function __construct(private readonly UserFacadeInterface $userFacade)
    {
    }

    public function isEligible(string $userId): bool
    {
        $user = $this->userFacade->getUser($userId);

        return null !== $user && $user->isActive && !$this->userFacade->hasPendingInvitation($userId);
    }
}
