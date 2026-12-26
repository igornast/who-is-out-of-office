<?php

declare(strict_types=1);

use App\Infrastructure\Slack\DTO\Slack\InteractiveNotificationDTO;
use App\Infrastructure\Slack\Enum\LeaveRequestDecisionViolationEnum;
use App\Infrastructure\Slack\UseCase\Command\SendDecisionRefusalCommandHandler;
use App\Shared\Enum\LeaveRequestStatusEnum;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

dataset('refusalReasons', [
    'not linked' => [
        LeaveRequestDecisionViolationEnum::NotLinked,
        "Nothing was changed. Your Slack account isn't linked to a user in Who's OOO. Add your Slack member ID in your <https://example.com/app/user/profile|profile settings>, then try again.",
    ],
    'inactive' => [
        LeaveRequestDecisionViolationEnum::Inactive,
        "Nothing was changed. Your account in Who's OOO is inactive.",
    ],
    'not allowed' => [
        LeaveRequestDecisionViolationEnum::NotAllowed,
        "Nothing was changed. You can't decide on this request. Admins can decide on any request except their own, and managers on requests from their direct reports.",
    ],
]);

beforeEach(function (): void {
    $this->httpClient = mock(HttpClientInterface::class);
    $this->urlGenerator = mock(UrlGeneratorInterface::class);

    $translator = new Translator('en');
    $translator->addLoader('yaml', new YamlFileLoader());
    $translator->addResource('yaml', __DIR__.'/../../../../../../translations/slack.en.yaml', 'en', 'slack');

    $this->handler = new SendDecisionRefusalCommandHandler(
        httpClient: $this->httpClient,
        urlGenerator: $this->urlGenerator,
        translator: $translator,
    );
});

it('sends the reason only to the person who clicked', function (LeaveRequestDecisionViolationEnum $violation, string $expectedText): void {
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: '123e4567-e89b-12d3-a456-426614174000',
        channel: 'C1234567890',
        responseUrl: 'https://hooks.slack.com/actions/T123/456/ABC',
        memberId: 'U123456'
    );

    $this->urlGenerator
        ->allows('generate')
        ->with('app_user_profile', [], UrlGeneratorInterface::ABSOLUTE_URL)
        ->andReturn('https://example.com/app/user/profile');

    $this->httpClient
        ->expects('request')
        ->once()
        ->with(
            Request::METHOD_POST,
            'https://hooks.slack.com/actions/T123/456/ABC',
            [
                'json' => [
                    'text' => $expectedText,
                    'response_type' => 'ephemeral',
                    'replace_original' => false,
                ],
            ]
        );

    $this->handler->handle($violation, $notificationDTO);
})->with('refusalReasons');

it('sends nothing without a response url', function (): void {
    $notificationDTO = new InteractiveNotificationDTO(
        status: LeaveRequestStatusEnum::Approved,
        type: 'leave-request',
        identifier: '123e4567-e89b-12d3-a456-426614174000',
        channel: 'C1234567890',
        responseUrl: null,
        memberId: 'U123456'
    );

    $this->urlGenerator
        ->expects('generate')
        ->never();

    $this->httpClient
        ->expects('request')
        ->never();

    $this->handler->handle(LeaveRequestDecisionViolationEnum::NotAllowed, $notificationDTO);
});
