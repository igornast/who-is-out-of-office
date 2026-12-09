<?php

declare(strict_types=1);

namespace App\Module\OAuth\UseCase\Query;

use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthGrantDTO;

class GetUserGrantsQueryHandler
{
    public function __construct(private readonly OAuthGrantRepositoryInterface $grantRepository)
    {
    }

    /** @return list<OAuthGrantDTO> */
    public function handle(string $userId): array
    {
        return $this->grantRepository->findForUser($userId);
    }
}
