<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\LeaveRequest;
use App\Infrastructure\Doctrine\Entity\LeaveRequestType;
use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Settings\SettingsFacade;
use App\Module\Settings\UseCase\Command\UpdateAppSettingsValueCommandHandler;
use App\Module\Settings\UseCase\Query\GetAllAppSettingsQueryHandler;
use App\Module\Settings\UseCase\Query\GetAppSettingsValueQueryHandler;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\LeaveRequestFacadeInterface;
use App\Shared\Facade\SlackFacadeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Component\Yaml\Yaml;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->client->disableReboot();
    $this->settingsFile = tempnam(sys_get_temp_dir(), 'app-settings-');
    slackRequestModeMessageStore($this->settingsFile);
    static::getContainer()->set(AppSettingsFacadeInterface::class, new SettingsFacade(
        new GetAppSettingsValueQueryHandler($this->settingsFile),
        new GetAllAppSettingsQueryHandler($this->settingsFile),
        new UpdateAppSettingsValueCommandHandler($this->settingsFile, new Filesystem()),
    ));
    $this->requestId = slackRequestModeMessagePendingRequest();
});

afterEach(function (): void {
    $em = static::getContainer()->get(EntityManagerInterface::class);
    $em->clear();
    $em->remove($em->find(LeaveRequest::class, $this->requestId));
    $em->flush();
    unlink($this->settingsFile);

    self::ensureKernelShutdown();
});

function slackRequestModeMessageStore(string $file, ?string $storedMode = null): void
{
    $settings = Yaml::parseFile(dirname(__DIR__, 3).'/_fixtures/files/app_setting.test.yaml');

    if (null !== $storedMode) {
        $settings['slack']['request_mode'] = $storedMode;
    }

    file_put_contents($file, Yaml::dump($settings));
}

function slackRequestModeMessageUser(string $email): User
{
    return testContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
}

function slackRequestModeMessagePendingRequest(): string
{
    $em = testContainer()->get(EntityManagerInterface::class);
    $leaveRequest = new LeaveRequest(
        id: Uuid::uuid4(),
        user: slackRequestModeMessageUser('user@whoisooo.app'),
        status: LeaveRequestStatusEnum::Pending,
        leaveType: $em->getRepository(LeaveRequestType::class)->findOneBy(['name' => 'Sick Leave']),
        startDate: new DateTimeImmutable('+30 days'),
        endDate: new DateTimeImmutable('+34 days'),
        workDays: 5,
    );
    $em->persist($leaveRequest);
    $em->flush();

    return $leaveRequest->id->toString();
}

function slackRequestModeMessageLastBlock(string $requestId): array
{
    $container = testContainer();
    $container->get(SlackFacadeInterface::class)->notifyOnNewLeaveRequest(
        $container->get(LeaveRequestFacadeInterface::class)->getById($requestId),
    );
    $messages = PantherTestCase::getNotifierMessages();
    $blocks = end($messages)->getOptions()->toArray()['blocks'];

    return end($blocks);
}

it('posts the block for the stored request mode', function (?string $storedMode, string $blockType): void {
    slackRequestModeMessageStore($this->settingsFile, $storedMode);

    expect(slackRequestModeMessageLastBlock($this->requestId)['type'])->toBe($blockType);
})->with([
    'missing key' => [null, 'actions'],
    'unknown value' => ['buttons', 'actions'],
    'informational' => ['informational', 'section'],
]);

it('applies a changed request mode to the next message without a restart', function (): void {
    $before = slackRequestModeMessageLastBlock($this->requestId);
    slackRequestModeMessageStore($this->settingsFile, 'informational');
    $after = slackRequestModeMessageLastBlock($this->requestId);

    expect($before['type'])->toBe('actions')
        ->and($after['type'])->toBe('section');
});

it('links to a page where the approver can decide', function (string $approverEmail): void {
    slackRequestModeMessageStore($this->settingsFile, 'informational');
    $url = sprintf('https://whoisooo.test/app/dashboard/team/leave-requests/%s', $this->requestId);

    expect(slackRequestModeMessageLastBlock($this->requestId)['text']['text'])->toBe(sprintf('<%s|View request>', $url));

    $this->client->loginUser(slackRequestModeMessageUser($approverEmail));
    $crawler = $this->client->request('GET', $url);

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->text())->toContain('John Doe')
        ->and($crawler->filter('[data-lr-action="approve"]')->count())->toBe(1)
        ->and($crawler->filter('[data-lr-action="reject"]')->count())->toBe(1);
})->with([
    'their manager' => 'elena.novak@whoisooo.app',
    'an admin' => 'admin@whoisooo.app',
]);
