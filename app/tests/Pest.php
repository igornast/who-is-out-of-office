<?php

use App\Infrastructure\Doctrine\Entity\PasswordResetToken;
use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Security\TotpSecretEncryptor;
use App\Shared\Enum\OAuthScopeEnum;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Handler\OAuth\Command\ExchangeAuthorizationCodeCommand;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\PantherTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

uses(PantherTestCase::class)
    ->beforeAll(fn () => self::ensureKernelShutdown())
    ->in('Functional');

function srcDirectory(string $path): string
{
    return dirname(__FILE__, 2).'/src'.$path;
}

function modules(): array
{
    return array_diff(scandir(srcDirectory('/Module')), ['.', '..']);
}

function createPantherClient(array $options = [], array $kernelOptions = [], array $managerOptions = []): Client
{
    $reflection = new ReflectionMethod(PantherTestCase::class, 'createPantherClient');
    $client = $reflection->invoke(null, $options, $kernelOptions, $managerOptions);

    return $client;
}

function createPasswordResetToken(EntityManagerInterface $em, string $userEmail, string $expiresAt = '+1 hour'): string
{
    $user = $em->getRepository(User::class)->findOneBy(['email' => $userEmail]);
    $rawToken = bin2hex(random_bytes(32));

    $entity = new PasswordResetToken(
        id: Uuid::uuid4(),
        token: hash('sha256', $rawToken),
        user: $user,
        expiresAt: new DateTimeImmutable($expiresAt),
    );

    $em->persist($entity);
    $em->flush();

    return $rawToken;
}

function loginUserWithLoginForm(Client $client, string $email, string $password): void
{
    $client->request('GET', '/login');
    $client->waitForVisibility('#username');

    $loginForm = $client->getCrawler()->selectButton('Sign in')->form();
    $loginForm['_username'] = $email;
    $loginForm['_password'] = $password;

    $client->submit($loginForm);

    $client->wait()->until(
        WebDriverExpectedCondition::not(WebDriverExpectedCondition::urlContains('/login')),
        sprintf('Login as %s did not leave /login within 30 seconds.', $email),
    );
}

function loginWithBrowserKitForm(KernelBrowser $client, string $email, string $password): void
{
    $client->request('GET', '/login');
    $loginForm = $client->getCrawler()->selectButton('Sign in')->form([
        '_username' => $email,
        '_password' => $password,
    ]);
    $client->submit($loginForm);
}

function withEnvOverride(string $name, string $value, callable $callback): mixed
{
    $serverExists = array_key_exists($name, $_SERVER);
    $serverValue = $_SERVER[$name] ?? null;
    $envExists = array_key_exists($name, $_ENV);
    $envValue = $_ENV[$name] ?? null;
    $processValue = getenv($name);

    $_SERVER[$name] = $value;
    $_ENV[$name] = $value;
    putenv($name.'='.$value);

    try {
        return $callback();
    } finally {
        if ($serverExists) {
            $_SERVER[$name] = $serverValue;
        } else {
            unset($_SERVER[$name]);
        }
        if ($envExists) {
            $_ENV[$name] = $envValue;
        } else {
            unset($_ENV[$name]);
        }
        if (false === $processValue) {
            putenv($name);
        } else {
            putenv($name.'='.$processValue);
        }
    }
}

function uniqueTestIp(): string
{
    return sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
}

function mintMcpAccessToken(string $userEmail, array $scopes = ['leave:read', 'leave:write']): string
{
    $container = testContainer();
    $facade = $container->get(OAuthFacadeInterface::class);
    $clientId = sprintf('mcp-test-client-%s', bin2hex(random_bytes(4)));
    $clientName = 'MCP test client';
    $container->get(OAuthClientRepositoryInterface::class)->recordConsent($clientId, $clientName, new DateTimeImmutable());
    $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $user = $container->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $userEmail]);
    $code = $facade->issueAuthorizationCode(new IssueAuthorizationCodeCommand(
        $user->id->toString(),
        $clientId,
        $clientName,
        'https://client.example/callback',
        $challenge,
        array_map(static fn (string $scope): OAuthScopeEnum => OAuthScopeEnum::from($scope), $scopes),
        'https://whoisooo.test/mcp',
    ));

    return $facade->exchangeAuthorizationCode(new ExchangeAuthorizationCodeCommand(
        $code,
        $clientId,
        'https://client.example/callback',
        $verifier,
        'https://whoisooo.test/mcp',
    ))->accessToken;
}

function testContainer(): ContainerInterface
{
    $method = new ReflectionMethod(KernelTestCase::class, 'getContainer');

    /** @var ContainerInterface $container */
    $container = $method->invoke(null);

    return $container;
}

function mcpPost(KernelBrowser $client, string $token, array $payload, array $server = []): array
{
    $client->request('POST', '/mcp', server: array_merge([
        'HTTP_HOST' => 'whoisooo.test',
        'HTTPS' => 'on',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'CONTENT_TYPE' => 'application/json',
    ], $server), content: json_encode($payload, JSON_THROW_ON_ERROR));

    if (429 === $client->getResponse()->getStatusCode()) {
        return [];
    }
    if ($client->getResponse()->getStatusCode() >= 400) {
        throw new RuntimeException(sprintf('MCP response %d: %s', $client->getResponse()->getStatusCode(), $client->getResponse()->getContent()));
    }
    try {
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException(sprintf('MCP response %d: %s', $client->getResponse()->getStatusCode(), $client->getResponse()->getContent()), 0, $exception);
    }
}

function enableTwoFactorFor(ContainerInterface $container, string $email, string $plainSecret): void
{
    $encrypted = $container->get(TotpSecretEncryptor::class)->encrypt($plainSecret);

    $container->get('doctrine')
        ->getConnection()
        ->executeStatement(
            'UPDATE user SET is_two_factor_enabled = 1, totp_secret = ? WHERE email = ?',
            [$encrypted, $email],
        );
}
