<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Email\Message\LeaveRequestEmailType;
use App\Infrastructure\Email\Message\SendLeaveRequestEmailMessage;
use App\Infrastructure\Slack\Repository\LeaveRequestSlackNotificationRepositoryInterface;
use App\Module\LeaveRequest\Event\LeaveRequestSavedEvent;
use App\Module\LeaveRequest\Message\LeaveRequestAutoApprovedMessage;
use App\Module\LeaveRequest\MessageHandler\LeaveRequestAutoApprovedMessageHandler;
use App\Module\Settings\SettingsFacade;
use App\Module\Settings\UseCase\Command\UpdateAppSettingsValueCommandHandler;
use App\Module\Settings\UseCase\Query\GetAllAppSettingsQueryHandler;
use App\Module\Settings\UseCase\Query\GetAppSettingsValueQueryHandler;
use App\Module\User\Repository\UserRepositoryInterface;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Tests\_fixtures\EnvOverride;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

const AUTO_APPROVED_SLACK_CHANNEL = 'C000APPROVE';
const AUTO_APPROVED_SLACK_MESSAGE_TS = '1700000000.000100';
const AUTO_APPROVED_SLACK_MEMBER = 'U-AUTO-APPROVED';

beforeEach(function (): void {
    static::bootKernel();
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $employee = $em->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $leaveRequest = new LeaveRequest(
        id: Uuid::uuid4(),
        user: $employee,
        status: LeaveRequestStatusEnum::Approved,
        leaveType: $em->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']),
        startDate: new DateTimeImmutable('+30 days'),
        endDate: new DateTimeImmutable('+34 days'),
        workDays: 5,
        isAutoApproved: true,
    );
    $em->persist($leaveRequest);
    $em->flush();

    $this->requestId = $leaveRequest->id->toString();
    $this->employeeId = $employee->id->toString();
    $this->settingsFile = tempnam(sys_get_temp_dir(), 'app-settings-');
});

afterEach(function (): void {
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $em->clear();
    $em->remove($em->find(LeaveRequest::class, $this->requestId));
    $em->flush();
    static::getContainer()->get(UserFacadeInterface::class)->disconnectSlack($this->employeeId);
    unlink($this->settingsFile);

    self::ensureKernelShutdown();
});

function autoApprovedSlackStoreRequestMode(string $file, string $requestMode): void
{
    $settings = Yaml::parseFile(dirname(__DIR__, 3).'/_fixtures/files/app_setting.test.yaml');
    $settings['slack']['request_mode'] = $requestMode;
    file_put_contents($file, Yaml::dump($settings));

    testContainer()->set(AppSettingsFacadeInterface::class, new SettingsFacade(
        new GetAppSettingsValueQueryHandler($file),
        new GetAllAppSettingsQueryHandler($file),
        new UpdateAppSettingsValueCommandHandler($file, new Filesystem()),
    ));
}

function autoApprovedSlackCalls(string $requestId, string $slackEnabled = 'true', bool $isUpdateRefused = false): array
{
    $calls = [];
    $container = testContainer();
    $container->set('http_client', new MockHttpClient(
        function (string $method, string $url, array $options) use (&$calls, $isUpdateRefused): MockResponse {
            $apiMethod = basename($url);
            $calls[] = ['api_method' => $apiMethod] + json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            $response = $isUpdateRefused && 'chat.update' === $apiMethod
                ? ['ok' => false, 'error' => 'message_not_found']
                : ['ok' => true, 'channel' => AUTO_APPROVED_SLACK_CHANNEL, 'ts' => AUTO_APPROVED_SLACK_MESSAGE_TS];

            return new MockResponse(json_encode($response, JSON_THROW_ON_ERROR));
        },
    ));

    $run = static function () use ($container, $requestId): void {
        $leaveRequestDTO = $container->get(LeaveRequestFacadeInterface::class)->getById($requestId);
        $container->get(EventDispatcherInterface::class)->dispatch(new LeaveRequestSavedEvent($leaveRequestDTO));
        $container->get(LeaveRequestAutoApprovedMessageHandler::class)(new LeaveRequestAutoApprovedMessage($requestId));
    };
    $environment = [
        'SLACK_DSN' => 'slack://xoxb-test@slack.invalid',
        'SLACK_AR_APPROVE_CHANNEL_ID' => AUTO_APPROVED_SLACK_CHANNEL,
        'SLACK_ENABLED' => $slackEnabled,
    ];
    foreach ($environment as $name => $value) {
        $run = static fn () => EnvOverride::run($name, $value, $run);
    }
    $run();

    return $calls;
}

function autoApprovedSlackEmailTypes(): array
{
    $messages = array_map(
        static fn (Envelope $envelope): object => $envelope->getMessage(),
        testContainer()->get('messenger.transport.async')->getSent(),
    );

    return array_map(
        static fn (SendLeaveRequestEmailMessage $message): LeaveRequestEmailType => $message->type,
        array_values(array_filter($messages, static fn (object $message): bool => $message instanceof SendLeaveRequestEmailMessage)),
    );
}

it('marks the approval message as auto-approved', function (string $requestMode, string $lastBlockType): void {
    autoApprovedSlackStoreRequestMode($this->settingsFile, $requestMode);

    $calls = autoApprovedSlackCalls($this->requestId);

    expect(array_column($calls, 'api_method'))->toBe(['chat.postMessage', 'chat.update'])
        ->and($calls[0]['blocks'][array_key_last($calls[0]['blocks'])]['type'])->toBe($lastBlockType)
        ->and($calls[1]['channel'])->toBe(AUTO_APPROVED_SLACK_CHANNEL)
        ->and($calls[1]['ts'])->toBe(AUTO_APPROVED_SLACK_MESSAGE_TS)
        ->and($calls[1]['text'])->toStartWith('Already auto approved - John Doe')
        ->and($calls[1])->not->toHaveKey('blocks');
})->with([
    'message with buttons' => ['interactive', 'actions'],
    'message with a link' => ['informational', 'section'],
]);

it('still sends the direct message and the email when Slack refuses the update', function (): void {
    static::getContainer()->get(UserRepositoryInterface::class)->updateSlackMemberId($this->employeeId, AUTO_APPROVED_SLACK_MEMBER);

    $calls = autoApprovedSlackCalls($this->requestId, isUpdateRefused: true);

    expect(array_column($calls, 'api_method'))->toBe(['chat.postMessage', 'chat.update', 'chat.postMessage'])
        ->and($calls[2]['channel'])->toBe(AUTO_APPROVED_SLACK_MEMBER)
        ->and(autoApprovedSlackEmailTypes())->toBe([LeaveRequestEmailType::PendingApproval, LeaveRequestEmailType::Approved]);
});

it('calls no Slack API and stores no message when Slack is disabled', function (): void {
    $calls = autoApprovedSlackCalls($this->requestId, slackEnabled: 'false');
    $notification = static::getContainer()->get(LeaveRequestSlackNotificationRepositoryInterface::class)
        ->findByLeaveRequestId($this->requestId);

    expect($calls)->toBe([])
        ->and($notification)->toBeNull()
        ->and(autoApprovedSlackEmailTypes())->toBe([LeaveRequestEmailType::PendingApproval, LeaveRequestEmailType::Approved]);
});
