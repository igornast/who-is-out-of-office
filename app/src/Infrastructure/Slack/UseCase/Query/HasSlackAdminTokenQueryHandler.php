<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\UseCase\Query;

use App\Infrastructure\Slack\Repository\SlackAdminTokenRepositoryInterface;

class HasSlackAdminTokenQueryHandler
{
    public function __construct(
        private readonly SlackAdminTokenRepositoryInterface $repository,
    ) {
    }

    public function handle(): bool
    {
        return $this->repository->hasToken();
    }
}
