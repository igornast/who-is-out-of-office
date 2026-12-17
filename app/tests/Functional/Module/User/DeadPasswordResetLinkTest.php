<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\PasswordResetTokenDTOFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

beforeEach(function (): void {
    $this->client = static::createClient();
    $doctrine = static::getContainer()->get('doctrine');
    $this->entityManager = $doctrine->getManager();
    $this->connection = $doctrine->getConnection();
    $this->originalPassword = $this->connection->fetchOne('SELECT password FROM user WHERE email = ?', ['user@whoisooo.app']);
    $this->message = static::getContainer()->get('translator')->trans('password_reset.reset.error', domain: 'messages');
});

afterEach(function (): void {
    $this->connection->executeStatement('UPDATE user SET password = ? WHERE email = ?', [$this->originalPassword, 'user@whoisooo.app']);
    $this->connection->executeStatement(
        'DELETE FROM password_reset_token WHERE user_id = (SELECT id FROM user WHERE email = ?)',
        ['user@whoisooo.app'],
    );
});

function createDeadPasswordResetToken(KernelBrowser $client, EntityManagerInterface $entityManager, string $state): string
{
    if ('unknown' === $state) {
        return bin2hex(random_bytes(32));
    }

    if ('expired' === $state) {
        return createPasswordResetToken($entityManager, 'user@whoisooo.app', '-1 minute');
    }

    $token = createPasswordResetToken($entityManager, 'user@whoisooo.app');
    $crawler = $client->request('GET', sprintf('/password-reset/%s', $token));
    $client->submit($crawler->selectButton('Reset Password')->form([
        'password_reset[password][first]' => 'newSecurePass123',
        'password_reset[password][second]' => 'newSecurePass123',
    ]));
    expect($client->getResponse()->headers->get('Location'))->toBe('/login');
    $client->getCookieJar()->clear();

    return $token;
}

function storedSessions(KernelBrowser $client): array
{
    return glob(sprintf('%s/*.mocksess', $client->getContainer()->getParameter('session.save_path')));
}

function expectNoSession(KernelBrowser $client, array $sessionsBefore): void
{
    expect($client->getResponse()->headers->getCookies())->toBe([])
        ->and($client->getRequest()->hasPreviousSession())->toBeFalse()
        ->and($client->getRequest()->getSession()->getId())->toBe('')
        ->and(storedSessions($client))->toBe($sessionsBefore);
}

it('sends a dead reset link to the request page with a notice and no session', function (string $state, string $method): void {
    $token = createDeadPasswordResetToken($this->client, $this->entityManager, $state);
    $sessionsBefore = storedSessions($this->client);
    $parameters = 'POST' === $method
        ? ['password_reset' => ['password' => ['first' => 'otherPass123', 'second' => 'otherPass123']]]
        : [];

    $this->client->request($method, sprintf('/password-reset/%s', $token), $parameters);

    expect($this->client->getResponse()->getStatusCode())->toBe(302)
        ->and($this->client->getResponse()->headers->get('Location'))->toBe('/password-reset/request?notice=invalid_link');
    expectNoSession($this->client, $sessionsBefore);

    $crawler = $this->client->followRedirect();

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('.alert')->count())->toBe(1)
        ->and($crawler->filter('.alert-danger')->text())->toBe($this->message);
    expectNoSession($this->client, $sessionsBefore);
})->with(['expired', 'used', 'unknown'])->with(['GET', 'POST']);

it('shows nothing for an unknown or malformed notice key', function (string $query): void {
    $crawler = $this->client->request('GET', sprintf('/password-reset/request?%s', $query));

    expect($this->client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('.alert')->count())->toBe(0)
        ->and($this->client->getResponse()->getContent())->not->toContain('injected-text');
})->with([
    'unknown key' => 'notice=injected-text',
    'empty key' => 'notice=',
    'list value' => 'notice[]=invalid_link',
    'map value' => 'notice[invalid_link]=injected-text',
]);

it('drops the notice once a new link is requested', function (): void {
    $crawler = $this->client->request('GET', '/password-reset/request?notice=invalid_link');
    $this->client->submit($crawler->selectButton('Send Reset Link')->form([
        'password_reset_request[email]' => 'nonexistent@example.com',
    ]));

    expect($this->client->getResponse()->headers->get('Location'))->toBe('/password-reset/request');

    $crawler = $this->client->followRedirect();

    expect($crawler->filter('.alert-danger')->count())->toBe(0)
        ->and($crawler->filter('.alert-success')->count())->toBe(1);

    $crawler = $this->client->request('GET', '/password-reset/request');

    expect($crawler->filter('.alert')->count())->toBe(0);
});

it('drops the notice when the email is rejected', function (): void {
    $crawler = $this->client->request('GET', '/password-reset/request?notice=invalid_link');

    expect($crawler->filter('.alert-danger')->count())->toBe(1);

    $crawler = $this->client->submit($crawler->selectButton('Send Reset Link')->form([
        'password_reset_request[email]' => 'not-an-email',
    ]));

    expect($this->client->getRequest()->getRequestUri())->toBe('/password-reset/request')
        ->and($crawler->filter('.invalid-feedback')->count())->toBe(1)
        ->and($crawler->filter('.alert-danger')->count())->toBe(0);
});

it('shows the notice once when the link dies during the submit', function (): void {
    $this->client->disableReboot();
    $userFacade = mock(UserFacadeInterface::class);
    $userFacade->allows('getPasswordResetToken')->andReturn(PasswordResetTokenDTOFixture::create());
    $userFacade->allows('resetPassword')->andReturn(false);
    static::getContainer()->set(UserFacadeInterface::class, $userFacade);
    $resetUrl = sprintf('/password-reset/%s', str_repeat('a', 64));
    $sessionsBefore = storedSessions($this->client);

    $crawler = $this->client->request('GET', $resetUrl);
    $this->client->submit($crawler->selectButton('Reset Password')->form([
        'password_reset[password][first]' => 'newSecurePass123',
        'password_reset[password][second]' => 'newSecurePass123',
    ]));

    expect($this->client->getResponse()->headers->get('Location'))->toBe('/password-reset/request?notice=invalid_link');
    expectNoSession($this->client, $sessionsBefore);

    $crawler = $this->client->followRedirect();

    expect($crawler->filter('.alert')->count())->toBe(1)
        ->and($crawler->filter('.alert-danger')->text())->toBe($this->message);

    foreach (['/password-reset/request', $resetUrl, '/login'] as $url) {
        $this->client->request('GET', $url);

        expect($this->client->getResponse()->getStatusCode())->toBe(200)
            ->and($this->client->getResponse()->getContent())->not->toContain($this->message);
    }
});
