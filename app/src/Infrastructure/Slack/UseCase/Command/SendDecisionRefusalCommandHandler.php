<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\UseCase\Command;

use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\Enum\LeaveRequestDecisionViolationEnum;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class SendDecisionRefusalCommandHandler
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function handle(LeaveRequestDecisionViolationEnum $violation, InteractiveNotificationDTO $notificationDTO): void
    {
        if (null === $notificationDTO->responseUrl) {
            return;
        }

        $text = $this->translator->trans(
            sprintf('decision.refused.%s', $violation->value),
            ['%url%' => $this->urlGenerator->generate('app_user_profile', [], UrlGeneratorInterface::ABSOLUTE_URL)],
            'slack',
        );

        $this->httpClient->request(
            method: Request::METHOD_POST,
            url: $notificationDTO->responseUrl,
            options: [
                'json' => [
                    'text' => $text,
                    'response_type' => 'ephemeral',
                    'replace_original' => false,
                ],
            ],
        );
    }
}
