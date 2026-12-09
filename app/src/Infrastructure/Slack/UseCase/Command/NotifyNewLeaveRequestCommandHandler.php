<?php

declare(strict_types=1);

namespace App\Infrastructure\Slack\UseCase\Command;

use App\Infrastructure\Slack\Exception\SlackNotificationPersistenceException;
use App\Infrastructure\Slack\Repository\LeaveRequestSlackNotificationRepositoryInterface;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Notifier\Bridge\Slack\SlackOptions;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class NotifyNewLeaveRequestCommandHandler
{
    public function __construct(
        #[Autowire(env: 'SLACK_AR_APPROVE_CHANNEL_ID')]
        private readonly string $requestsApproveChannelId,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ChatterInterface $chatter,
        private readonly LeaveRequestSlackNotificationRepositoryInterface $slackNotificationRepository,
    ) {
    }

    public function handle(LeaveRequestDTO $leaveRequestDTO): void
    {
        $options = new SlackOptions([
            'channel' => $this->requestsApproveChannelId,
            'blocks' => [
                [
                    'type' => 'header',
                    'text' => [
                        'type' => 'plain_text',
                        'text' => sprintf(
                            'New absence request from %s %s',
                            $leaveRequestDTO->user->firstName,
                            $leaveRequestDTO->user->lastName
                        ),
                        'emoji' => true,
                    ],
                ],
                [
                    'type' => 'divider',
                ],
                [
                    'type' => 'section',
                    'fields' => [
                        [
                            'type' => 'mrkdwn',
                            'text' => sprintf('*Type:* %s', $leaveRequestDTO->leaveType->name),
                        ],
                        [
                            'type' => 'mrkdwn',
                            'text' => sprintf(
                                '*Created by:* <%s|%s %s>',
                                $this->urlGenerator->generate(
                                    'app_dashboard_app_users_detail',
                                    ['entityId' => $leaveRequestDTO->user->id],
                                    UrlGeneratorInterface::ABSOLUTE_URL
                                ),
                                $leaveRequestDTO->user->firstName,
                                $leaveRequestDTO->user->lastName
                            ),
                        ],
                    ],
                ],
                [
                    'type' => 'section',
                    'fields' => [
                        [
                            'type' => 'mrkdwn',
                            'text' => sprintf(
                                '*When:* %s - %s',
                                $leaveRequestDTO->startDate->format('M d, Y'),
                                $leaveRequestDTO->endDate->format('M d, Y')
                            ),
                        ],
                    ],
                ],
                [
                    'type' => 'actions',
                    'elements' => [
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => ' ✅ Approve ', 'emoji' => true],
                            'style' => 'primary',
                            'value' => sprintf(
                                'leave-request_%s_%s',
                                LeaveRequestStatusEnum::Approved->value,
                                $leaveRequestDTO->id->toString()
                            ),
                        ],
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => ' 🚫 Reject ', 'emoji' => true],
                            'value' => sprintf(
                                'leave-request_%s_%s',
                                LeaveRequestStatusEnum::Rejected->value,
                                $leaveRequestDTO->id->toString()
                            ),
                        ],
                    ],
                ],
            ],
        ]);

        $sentMessage = $this->chatter->send(new ChatMessage('Absence Approval Request')->options($options));

        if (null !== $sentMessage && null !== $sentMessage->getMessageId()) {
            try {
                $this->slackNotificationRepository->save(
                    $leaveRequestDTO->id->toString(),
                    $this->requestsApproveChannelId,
                    $sentMessage->getMessageId(),
                );
            } catch (\Throwable $exception) {
                throw new SlackNotificationPersistenceException($exception);
            }
        }
    }
}
