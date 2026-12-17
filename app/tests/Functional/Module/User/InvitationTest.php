<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\Invitation;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Doctrine\Repository\InvitationRepository;
use App\Tests\_fixtures\EnvOverride;

beforeEach(function (): void {
    $kernel = static::bootKernel();
    $this->entityManager = $kernel->getContainer()
        ->get('doctrine')
        ->getManager();
});

it('displays the invitation form for a valid token', function (): void {
    $client = createPantherClient();
    $client->request('GET', '/invitation/test-invitation-token-abc123');

    $content = $client->getCrawler()->text();

    expect($content)
        ->toContain('Complete Your Account')
        ->toContain('First Name')
        ->toContain('Last Name')
        ->toContain('Date of Birth')
        ->toContain('Password')
        ->toContain('Repeat Password')
        ->toContain('Create Account')
        ->and($client->getCrawler()->filter('script[type="importmap"]')->count())->toBe(1);
});

it('redirects an unknown invitation token to the login page with a notice', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $client->request('GET', '/invitation/invalid-token-that-does-not-exist');

    expect($client->getResponse()->getStatusCode())->toBe(302)
        ->and($client->getResponse()->headers->get('Location'))->toBe('/login?notice=invalid_invitation');

    $notice = static::getContainer()->get('translator')->trans('invitation.invalid_link', domain: 'messages');

    $crawler = $client->followRedirect();

    expect($crawler->filter('.alert-notice')->count())->toBe(1)
        ->and($crawler->filter('.alert-notice')->text())->toBe($notice);

    $crawler = $client->request('GET', '/login');

    expect($crawler->filter('.alert-notice')->count())->toBe(0);
});

it('writes no session while a dead invitation link leads to the login page', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $sessionFiles = sprintf('%s/sessions/*.mocksess', static::getContainer()->getParameter('kernel.cache_dir'));
    $storedSessions = glob($sessionFiles);

    $client->request('GET', '/invitation/invalid-token-that-does-not-exist');

    expect($client->getResponse()->getStatusCode())->toBe(302)
        ->and($client->getResponse()->headers->getCookies())->toBe([])
        ->and(glob($sessionFiles))->toBe($storedSessions);

    $client->followRedirect();

    expect($client->getRequest()->getPathInfo())->toBe('/login')
        ->and($client->getResponse()->getStatusCode())->toBe(200)
        ->and($client->getResponse()->headers->getCookies())->toBe([])
        ->and(glob($sessionFiles))->toBe($storedSessions)
        ->and($client->getCookieJar()->all())->toBe([]);
});

it('does not mention Slackbot in the invitation form when Slack is disabled', function (): void {
    EnvOverride::run('SLACK_ENABLED', 'false', function (): void {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $response = $client->request('GET', '/invitation/test-invitation-token-validation');

        $content = $response->text();
        $neutralHelp = static::getContainer()->get('translator')->trans(
            'invitation.field.birth_date_help_without_slack',
            domain: 'messages',
        );

        expect($content)
            ->not->toContain('Slackbot')
            ->toContain($neutralHelp);
    });
});

it('mentions Slackbot in the invitation form by default', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $response = $client->request('GET', '/invitation/test-invitation-token-validation');

    expect($response->text())->toContain('Slackbot');
});

it('confirms the activated account on the login page once', function (): void {
    static::ensureKernelShutdown();
    $client = static::createClient();
    $connection = static::getContainer()->get('doctrine')->getConnection();
    $entityManager = static::getContainer()->get('doctrine')->getManager();
    $user = $entityManager->getRepository(User::class)->findOneBy(['email' => 'invited3@whoisooo.app']);
    $userId = $user->id->toString();
    $originalUser = $connection->fetchAssociative(
        'SELECT first_name, last_name, password, is_active FROM user WHERE email = ?',
        ['invited3@whoisooo.app'],
    );
    static::getContainer()->get(InvitationRepository::class)->replaceForUser($userId, 'login-confirmation-token');
    $message = static::getContainer()->get('translator')->trans('invitation.flash.activated', domain: 'messages');

    try {
        $crawler = $client->request('GET', '/invitation/login-confirmation-token');
        $client->submit($crawler->selectButton('Create Account')->form([
            'user_invitation[firstName]' => 'Jane',
            'user_invitation[lastName]' => 'Smith',
            'user_invitation[password][first]' => 'securePass123',
            'user_invitation[password][second]' => 'securePass123',
        ]));

        expect($client->getResponse()->getStatusCode())->toBe(302)
            ->and($client->getResponse()->headers->get('Location'))->toBe('/app/dashboard');

        $client->followRedirect();
        $crawler = $client->followRedirect();

        expect($client->getRequest()->getPathInfo())->toBe('/login')
            ->and($crawler->filter('.alert-confirmation')->count())->toBe(1)
            ->and($crawler->filter('.alert-confirmation')->text())->toBe($message)
            ->and($crawler->filter('.alert-notice')->count())->toBe(0);

        $crawler = $client->request('GET', '/login');

        expect($crawler->filter('.alert-confirmation')->count())->toBe(0);

        loginWithBrowserKitForm($client, 'invited3@whoisooo.app', 'securePass123');
        $client->followRedirect();

        expect($client->getRequest()->getPathInfo())->toBe('/app/dashboard')
            ->and($client->getResponse()->getStatusCode())->toBe(200)
            ->and($client->getResponse()->getContent())->not->toContain($message);
    } finally {
        $connection->update('user', $originalUser, ['email' => 'invited3@whoisooo.app']);
    }
});

it('completes the invitation, activates the account and shows the notice when the link is reused', function (): void {
    $client = createPantherClient();
    $client->request('GET', '/invitation/test-invitation-token-abc123');

    $client->waitFor('button[type="submit"]');

    $client->executeScript("
        document.querySelector('#user_invitation_firstName').value = 'Jane';
        document.querySelector('#user_invitation_lastName').value = 'Smith';
        document.querySelector('#user_invitation_password_first').value = 'securePass123';
        document.querySelector('#user_invitation_password_second').value = 'securePass123';
    ");

    $client->getCrawler()->filter('button[type="submit"]')->click();

    $client->waitFor('.login-card');

    expect($client->getCurrentURL())->toEndWith('/login');

    $this->entityManager->clear();

    $user = $this->entityManager
        ->getRepository(User::class)
        ->findOneBy(['email' => 'invited@whoisooo.app']);

    expect($user)
        ->firstName->toBe('Jane')
        ->lastName->toBe('Smith')
        ->isActive->toBeTrue()
        ->birthDate->toBeNull();

    $invitation = $this->entityManager
        ->getRepository(Invitation::class)
        ->findOneBy(['token' => 'test-invitation-token-abc123']);

    expect($invitation)->toBeNull();

    $client->request('GET', '/invitation/test-invitation-token-abc123');
    $client->waitFor('.login-card');

    $notice = static::getContainer()->get('translator')->trans('invitation.invalid_link', domain: 'messages');

    expect($client->getCurrentURL())->toEndWith('/login?notice=invalid_invitation')
        ->and($client->getCrawler()->filter('.alert-notice')->count())->toBe(1)
        ->and($client->getCrawler()->filter('.alert-notice')->text())->toBe($notice);
});

it('shows validation error when passwords do not match', function (): void {
    $client = createPantherClient();
    $client->request('GET', '/invitation/test-invitation-token-validation');

    $client->waitFor('button[type="submit"]');

    $client->executeScript("
        document.querySelector('#user_invitation_firstName').value = 'Jane';
        document.querySelector('#user_invitation_lastName').value = 'Smith';
        document.querySelector('#user_invitation_password_first').value = 'password123';
        document.querySelector('#user_invitation_password_second').value = 'differentPassword';
    ");

    $client->getCrawler()->filter('button[type="submit"]')->click();

    $client->waitFor('.invalid-feedback', 10);

    $content = $client->getCrawler()->text();

    expect($content)->toContain('Passwords must match');
});
