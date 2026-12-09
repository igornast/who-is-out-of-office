<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Command;

use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;

class RevokeAllGrantsForUserCommandHandler
{
    public function __construct(private readonly OAuthGrantRepositoryInterface $grantRepository)
    {
    }

    public function handle(string $userId): int
    {
        return $this->grantRepository->deleteAllForUser($userId);
    }
}
