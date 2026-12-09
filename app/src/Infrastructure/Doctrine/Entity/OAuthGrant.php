<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Entity;

use App\Infrastructure\Traits\TimestampableTrait;
use Ramsey\Uuid\UuidInterface;

class OAuthGrant
{
    use TimestampableTrait;

    /** @param list<string> $scopes */
    public function __construct(
        public UuidInterface $id,
        public array $scopes,
        public string $resource,
        public User $user,
        public OAuthClient $oauthClient,
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {
        $this->initializeTimestamps();
    }
}
