<?php

declare(strict_types=1);

use App\Infrastructure\Slack\Exception\SlackNotificationPersistenceException;
use App\Infrastructure\Slack\Repository\LeaveRequestSlackNotificationRepositoryInterface;
use App\Infrastructure\Slack\UseCase\Command\NotifyNewLeaveRequestCommandHandler;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\SlackRequestModeEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Notifier\Bridge\Slack\SlackOptions;
use Symfony\Component\Notifier\Bridge\Slack\SlackSentMessage;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

beforeEach(function (): void {
    $this->requestsApproveChannelId = 'C1234567890';
    $this->urlGenerator = mock(UrlGeneratorInterface::class);
    $this->chatter = mock(ChatterInterface::class);
    $this->slackNotificationRepository = mock(LeaveRequestSlackNotificationRepositoryInterface::class);
    $this->appSettingsFacade = mock(AppSettingsFacadeInterface::class);
    $this->appSettingsFacade
        ->allows('slackRequestMode')
        ->andReturn(SlackRequestModeEnum::Interactive)
        ->byDefault();

    $translator = new Translator('en');
    $translator->addLoader('array', new ArrayLoader());
    $translator->addResource('array', ['new_request.view_link' => 'Marker link text'], 'en', 'slack');

    $this->handler = new NotifyNewLeaveRequestCommandHandler(
        requestsApproveChannelId: $this->requestsApproveChannelId,
        urlGenerator: $this->urlGenerator,
        chatter: $this->chatter,
        slackNotificationRepository: $this->slackNotificationRepository,
        appSettingsFacade: $this->appSettingsFacade,
        translator: $translator,
    );
});

it('sends slack notification with correct message structure', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('123e4567-e89b-12d3-a456-426614174000'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);

    $expectedUrl = 'https://example.com/app/dashboard/users/detail/'.$leaveRequestDTO->user->id;

    $this->urlGenerator
        ->expects('generate')
        ->once()
        ->with(
            'app_dashboard_app_users_detail',
            ['entityId' => $leaveRequestDTO->user->id],
            UrlGeneratorInterface::ABSOLUTE_URL
        )
        ->andReturn($expectedUrl);

    $sentMessage = new SlackSentMessage(
        new ChatMessage('test'),
        'slack',
        $this->requestsApproveChannelId,
        '1234567890.123456',
    );

    $this->chatter
        ->expects('send')
        ->once()
        ->withArgs(function (ChatMessage $message) use ($leaveRequestDTO, $expectedUrl) {
            $options = $message->getOptions();

            expect($options)->toBeInstanceOf(SlackOptions::class);

            $blocks = $options->toArray()['blocks'];

            expect($blocks[0]['type'])->toBe('header')
                ->and($blocks[0]['text']['type'])->toBe('plain_text')
                ->and($blocks[0]['text']['text'])->toBe(sprintf(
                    'New absence request from %s %s',
                    $leaveRequestDTO->user->firstName,
                    $leaveRequestDTO->user->lastName
                ))
                ->and($blocks[0]['text']['emoji'])->toBeTrue()
                ->and($blocks[1]['type'])->toBe('divider')
                ->and($blocks[2]['type'])->toBe('section')
                ->and($blocks[2]['fields'][0]['type'])->toBe('mrkdwn')
                ->and($blocks[2]['fields'][0]['text'])->toBe(sprintf('*Type:* %s', $leaveRequestDTO->leaveType->name))
                ->and($blocks[2]['fields'][1]['type'])->toBe('mrkdwn')
                ->and($blocks[2]['fields'][1]['text'])->toBe(sprintf(
                    '*Created by:* <%s|%s %s>',
                    $expectedUrl,
                    $leaveRequestDTO->user->firstName,
                    $leaveRequestDTO->user->lastName
                ))
                ->and($blocks[3]['type'])->toBe('section')
                ->and($blocks[3]['fields'][0]['type'])->toBe('mrkdwn')
                ->and($blocks[3]['fields'][0]['text'])->toBe(sprintf(
                    '*When:* %s - %s',
                    $leaveRequestDTO->startDate->format('M d, Y'),
                    $leaveRequestDTO->endDate->format('M d, Y')
                ))
                ->and($blocks[4]['type'])->toBe('actions')
                ->and($blocks[4]['elements'][0]['type'])->toBe('button')
                ->and($blocks[4]['elements'][0]['text']['text'])->toBe(' ✅ Approve ')
                ->and($blocks[4]['elements'][0]['style'])->toBe('primary')
                ->and($blocks[4]['elements'][0]['value'])->toBe(sprintf(
                    'leave-request_%s_%s',
                    LeaveRequestStatusEnum::Approved->value,
                    $leaveRequestDTO->id->toString()
                ))
                ->and($blocks[4]['elements'][1]['type'])->toBe('button')
                ->and($blocks[4]['elements'][1]['text']['text'])->toBe(' 🚫 Reject ')
                ->and($blocks[4]['elements'][1]['value'])->toBe(sprintf(
                    'leave-request_%s_%s',
                    LeaveRequestStatusEnum::Rejected->value,
                    $leaveRequestDTO->id->toString()
                ))
                ->and($options->toArray()['channel'])->toBe($this->requestsApproveChannelId)
                ->and($message->getSubject())->toBe('Absence Approval Request');

            return true;
        })
        ->andReturn($sentMessage);

    $this->slackNotificationRepository
        ->expects('save')
        ->once()
        ->with(
            $leaveRequestDTO->id->toString(),
            $this->requestsApproveChannelId,
            '1234567890.123456',
        );

    $this->handler->handle($leaveRequestDTO);
});

it('does not save notification when chatter returns null', function () {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('123e4567-e89b-12d3-a456-426614174000'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);

    $this->urlGenerator
        ->expects('generate')
        ->once()
        ->andReturn('https://example.com/test');

    $this->chatter
        ->expects('send')
        ->once()
        ->andReturn(null);

    $this->slackNotificationRepository
        ->expects('save')
        ->never();

    $this->handler->handle($leaveRequestDTO);
});

it('wraps notification persistence failures after sending', function (): void {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('123e4567-e89b-12d3-a456-426614174000'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);
    $exception = new RuntimeException('Notification persistence failed.');

    $this->urlGenerator
        ->expects('generate')
        ->once()
        ->andReturn('https://example.com/test');
    $this->chatter
        ->expects('send')
        ->once()
        ->andReturn(new SlackSentMessage(new ChatMessage('test'), 'slack', $this->requestsApproveChannelId, '1234567890.123456'));
    $this->slackNotificationRepository
        ->expects('save')
        ->once()
        ->andThrow($exception);

    expect(function () use ($leaveRequestDTO): void {
        $this->handler->handle($leaveRequestDTO);
    })
        ->toThrow(SlackNotificationPersistenceException::class, $exception->getMessage());
});

it('changes only the last block in informational mode', function (): void {
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'id' => Uuid::fromString('123e4567-e89b-12d3-a456-426614174000'),
        'status' => LeaveRequestStatusEnum::Pending,
        'approvedBy' => null,
    ]);
    $messages = [];

    $this->appSettingsFacade
        ->expects('slackRequestMode')
        ->twice()
        ->andReturn(SlackRequestModeEnum::Interactive, SlackRequestModeEnum::Informational);
    $this->urlGenerator
        ->expects('generate')
        ->twice()
        ->with(
            'app_dashboard_app_users_detail',
            ['entityId' => $leaveRequestDTO->user->id],
            UrlGeneratorInterface::ABSOLUTE_URL
        )
        ->andReturn('https://example.com/user');
    $this->urlGenerator
        ->expects('generate')
        ->once()
        ->with(
            'app_dashboard_app_team_leave_requests_detail',
            ['entityId' => $leaveRequestDTO->id->toString()],
            UrlGeneratorInterface::ABSOLUTE_URL
        )
        ->andReturn('https://example.com/team/request');
    $this->chatter
        ->expects('send')
        ->twice()
        ->andReturnUsing(function (ChatMessage $message) use (&$messages) {
            $messages[] = $message;
        });

    $this->handler->handle($leaveRequestDTO);
    $this->handler->handle($leaveRequestDTO);

    [$interactive, $informational] = $messages;
    $interactiveOptions = $interactive->getOptions()->toArray();
    $informationalOptions = $informational->getOptions()->toArray();

    expect($interactiveOptions['blocks'])->toHaveCount(5)
        ->and($informationalOptions['blocks'])->toHaveCount(5)
        ->and($informational->getSubject())->toBe($interactive->getSubject())
        ->and($informationalOptions['channel'])->toBe($interactiveOptions['channel'])
        ->and(array_slice($informationalOptions['blocks'], 0, 4))->toBe(array_slice($interactiveOptions['blocks'], 0, 4))
        ->and($interactiveOptions['blocks'][4]['type'])->toBe('actions')
        ->and($informationalOptions['blocks'][4])->toBe([
            'type' => 'section',
            'text' => ['type' => 'mrkdwn', 'text' => '<https://example.com/team/request|Marker link text>'],
        ]);
});
