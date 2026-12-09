<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Entity;

use App\Infrastructure\Traits\TimestampableTrait;
use Ramsey\Uuid\UuidInterface;

class OAuthAuthorizationCode
{
    use TimestampableTrait;

    /** @param list<string> $scopes */
    public function __construct(
        public UuidInterface $id,
        public string $codeHash,
        public string $redirectUri,
        public string $codeChallenge,
        public array $scopes,
        public string $resource,
        public \DateTimeImmutable $expiresAt,
        public User $user,
        public OAuthClient $oauthClient,
        public ?OAuthGrant $oauthGrant = null,
        public ?\DateTimeImmutable $usedAt = null,
    ) {
        $this->initializeTimestamps();
    }
}
