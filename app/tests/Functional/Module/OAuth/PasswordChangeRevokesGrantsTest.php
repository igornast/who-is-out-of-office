<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthServerConfig;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;

const PASSWORD_REVOCATION_USER = 'user@whoisooo.app';
const PASSWORD_REVOCATION_OTHER_USER = 'manager@whoisooo.app';

beforeEach(function (): void {
    self::ensureKernelShutdown();
    self::bootKernel();
    self::getContainer()->set(OAuthServerConfig::class, new OAuthServerConfig('https://whoisooo.test', 'test'));
    passwordRevocationCleanOAuthData(static::getContainer());
});

afterEach(function (): void {
    passwordRevocationCleanOAuthData(static::getContainer());
    self::ensureKernelShutdown();
});

function passwordRevocationCleanOAuthData(ContainerInterface $container): void
{
    $connection = $container->get(Connection::class);
    $connection->executeStatement('DELETE FROM oauth_access_token');
    $connection->executeStatement('DELETE FROM oauth_refresh_token');
    $connection->executeStatement('DELETE FROM oauth_authorization_code');
    $connection->executeStatement('DELETE FROM oauth_grant');
    $connection->executeStatement('DELETE FROM oauth_client');
}

/** @return array{access_token: string, user_id: string} */
function passwordRevocationMintToken(ContainerInterface $container, string $email, string $clientName): array
{
    $connection = $container->get(Connection::class);
    $userId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', [$email]);
    $oauthFacade = $container->get(OAuthFacadeInterface::class);
    $client = (object) ['clientId' => 'password-revocation-client-'.bin2hex(random_bytes(4))];
    $container->get(OAuthClientRepositoryInterface::class)->recordConsent($client->clientId, $clientName, new DateTimeImmutable());
    $verifier = str_pad('verifier-'.hash('sha256', $email), 43, 'x');
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = $oauthFacade->issueAuthorizationCode(new IssueAuthorizationCodeCommand(
        userId: $userId,
        clientId: $client->clientId,
        clientName: $clientName,
        redirectUri: 'https://client.example/callback',
        codeChallenge: $challenge,
        scopes: [OAuthScopeEnum::LeaveRead],
        resource: 'https://whoisooo.test/mcp',
    ));
    $pair = $oauthFacade->exchangeAuthorizationCode(new ExchangeAuthorizationCodeCommand(
        code: $code,
        clientId: $client->clientId,
        redirectUri: 'https://client.example/callback',
        codeVerifier: $verifier,
        resource: 'https://whoisooo.test/mcp',
    ));

    return ['access_token' => $pair->accessToken, 'user_id' => $userId];
}

function passwordRevocationSubmitChange(AbstractBrowser $client): void
{
    $client->request('GET', '/app/settings/account-security');
    $form = $client->getCrawler()->selectButton('Update Password')->form([
        'change_password_form[currentPassword]' => '123',
        'change_password_form[newPassword][first]' => 'newSecurePass123',
        'change_password_form[newPassword][second]' => 'newSecurePass123',
    ]);
    $client->submit($form);
}

it('drops every connection after a password change on account security', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $targetUserId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', [PASSWORD_REVOCATION_USER]);
    $originalPasswordHash = (string) $connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]);
    $targetToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_USER, 'Password change test client');
    $otherToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_OTHER_USER, 'Password change other client');

    try {
        expect($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$targetUserId]))->toBeGreaterThanOrEqual(1)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($targetToken['access_token']))->not->toBeNull();

        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        loginWithBrowserKitForm($client, PASSWORD_REVOCATION_USER, '123');
        passwordRevocationSubmitChange($client);

        expect($client->getResponse()->isRedirection())->toBeTrue()
            ->and($connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]))->not->toBe($originalPasswordHash)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$targetUserId]))->toBe(0)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($targetToken['access_token']))->toBeNull()
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$otherToken['user_id']]))->toBe(1)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($otherToken['access_token']))->not->toBeNull();
    } finally {
        $connection->executeStatement('UPDATE user SET password = ? WHERE id = ?', [$originalPasswordHash, $targetUserId]);
    }
});

it('drops every connection after a password reset', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $targetUserId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', [PASSWORD_REVOCATION_USER]);
    $originalPasswordHash = (string) $connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]);
    $targetToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_USER, 'Password reset test client');
    $otherToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_OTHER_USER, 'Password reset other client');
    $resetToken = createPasswordResetToken(self::getContainer()->get('doctrine')->getManager(), PASSWORD_REVOCATION_USER);

    try {
        expect($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$targetUserId]))->toBeGreaterThanOrEqual(1)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($targetToken['access_token']))->not->toBeNull();

        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        $crawler = $client->request('GET', '/password-reset/'.$resetToken);
        $form = $crawler->selectButton('Reset Password')->form([
            'password_reset[password][first]' => 'newSecurePass123',
            'password_reset[password][second]' => 'newSecurePass123',
        ]);
        $client->submit($form);

        expect($client->getResponse()->isRedirection())->toBeTrue()
            ->and($connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]))->not->toBe($originalPasswordHash)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$targetUserId]))->toBe(0)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($targetToken['access_token']))->toBeNull()
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$otherToken['user_id']]))->toBe(1)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($otherToken['access_token']))->not->toBeNull();
    } finally {
        $connection->executeStatement('UPDATE user SET password = ? WHERE id = ?', [$originalPasswordHash, $targetUserId]);
    }
});

it('drops every connection after an admin sets a new password', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $targetUserId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', [PASSWORD_REVOCATION_USER]);
    $originalPasswordHash = (string) $connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]);
    $targetToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_USER, 'Admin password change client');
    $otherToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_OTHER_USER, 'Admin password change other client');

    try {
        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        loginWithBrowserKitForm($client, 'admin@whoisooo.app', '123');
        $crawler = $client->request('GET', sprintf('/app/dashboard/my-organization/%s/edit', $targetUserId));
        $form = $crawler->filter('button.action-saveAndReturn')->form();
        $form['User[plainPassword]'] = 'newAdminSecurePass123';
        $client->submit($form);

        expect($client->getResponse()->isRedirection())->toBeTrue()
            ->and($connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]))->not->toBe($originalPasswordHash)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$targetUserId]))->toBe(0)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($targetToken['access_token']))->toBeNull()
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$otherToken['user_id']]))->toBe(1)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($otherToken['access_token']))->not->toBeNull();
    } finally {
        $connection->executeStatement('UPDATE user SET password = ? WHERE id = ?', [$originalPasswordHash, $targetUserId]);
    }
});

it('keeps connections when an admin edits a user without setting a password', function (): void {
    $connection = self::getContainer()->get(Connection::class);
    $targetUserId = (string) $connection->fetchOne('SELECT id FROM user WHERE email = ?', [PASSWORD_REVOCATION_USER]);
    $originalPasswordHash = (string) $connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]);
    $targetToken = passwordRevocationMintToken(static::getContainer(), PASSWORD_REVOCATION_USER, 'Admin profile edit client');

    try {
        $client = static::createClient([], ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
        loginWithBrowserKitForm($client, 'admin@whoisooo.app', '123');
        $crawler = $client->request('GET', sprintf('/app/dashboard/my-organization/%s/edit', $targetUserId));
        $form = $crawler->filter('button.action-saveAndReturn')->form();
        $client->submit($form);

        expect($client->getResponse()->isRedirection())->toBeTrue()
            ->and($connection->fetchOne('SELECT password FROM user WHERE id = ?', [$targetUserId]))->toBe($originalPasswordHash)
            ->and($connection->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = ?', [$targetUserId]))->toBe(1)
            ->and(self::getContainer()->get(OAuthFacadeInterface::class)->validateAccessToken($targetToken['access_token']))->not->toBeNull();
    } finally {
        $connection->executeStatement('UPDATE user SET password = ? WHERE id = ?', [$originalPasswordHash, $targetUserId]);
    }
});
