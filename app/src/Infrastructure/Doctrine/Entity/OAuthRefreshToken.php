<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Entity;

use App\Infrastructure\Traits\TimestampableTrait;
use Ramsey\Uuid\UuidInterface;

class OAuthRefreshToken
{
    use TimestampableTrait;

    /** @param list<string> $scopes */
    public function __construct(
        public UuidInterface $id,
        public string $tokenHash,
        public array $scopes,
        public \DateTimeImmutable $expiresAt,
        public OAuthGrant $oauthGrant,
        public ?\DateTimeImmutable $rotatedAt = null,
    ) {
        $this->initializeTimestamps();
    }
}
