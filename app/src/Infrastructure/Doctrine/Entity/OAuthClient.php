<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Entity;

use App\Infrastructure\Traits\TimestampableTrait;
use Ramsey\Uuid\UuidInterface;

class OAuthClient
{
    use TimestampableTrait;

    public function __construct(
        public UuidInterface $id,
        public string $clientId,
        public string $clientName,
        public \DateTimeImmutable $lastConsentedAt,
    ) {
        $this->initializeTimestamps();
    }
}
