<?php

declare(strict_types=1);

namespace App\Module\OAuth\DTO;

use Symfony\Component\Validator\Constraints as Assert;

class OAuthConsentDTO
{
    public const string DECISION_APPROVE = 'approve';
    public const string DECISION_DENY = 'deny';

    public function __construct(
        #[Assert\NotBlank]
        public string $requestId = '',
        #[Assert\NotBlank]
        #[Assert\Choice(choices: [self::DECISION_APPROVE, self::DECISION_DENY])]
        public string $decision = '',
    ) {
    }
}
