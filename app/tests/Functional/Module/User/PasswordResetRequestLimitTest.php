<?php

declare(strict_types=1);

const LIMITED_RESET_EMAIL = 'mei.chen@whoisooo.app';

beforeEach(function (): void {
    $this->client = static::createClient([], ['REMOTE_ADDR' => uniqueTestIp()]);
    $this->connection = static::getContainer()->get('doctrine')->getConnection();
    static::getContainer()->get('cache.rate_limiter')->clear();

    $this->storedToken = fn (): string|false => $this->connection->fetchOne(
        'SELECT token FROM password_reset_token WHERE user_id = (SELECT id FROM user WHERE email = ?)',
        [LIMITED_RESET_EMAIL],
    );
    $this->retryAfter = fn (string $limiter, string $key): int => static::getContainer()
        ->get(sprintf('limiter.%s', $limiter))->create($key)->consume()->getRetryAfter()->getTimestamp();
    $this->requestReset = function (string $email, int $expectedMails): array {
        $crawler = $this->client->request('GET', '/password-reset/request');
        $this->client->submit($crawler->selectButton('Send Reset Link')->form([
            'password_reset_request[email]' => $email,
        ]));
        $response = $this->client->getResponse();
        static::assertEmailCount($expectedMails);

        return [
            'status' => $response->getStatusCode(),
            'location' => $response->headers->get('Location'),
            'message' => $this->client->followRedirect()->filter('.alert-success')->text(),
        ];
    };
});

afterEach(function (): void {
    $this->connection->executeStatement(
        'DELETE FROM password_reset_token WHERE user_id = (SELECT id FROM user WHERE email = ?)',
        [LIMITED_RESET_EMAIL],
    );
    static::getContainer()->get('cache.rate_limiter')->clear();
});

it('sends at most three reset mails per hour to one address and keeps the last link', function (): void {
    $startedAt = time();
    foreach (range(1, 3) as $ignored) {
        $withinLimit = ($this->requestReset)(LIMITED_RESET_EMAIL, 1);
    }
    $lastToken = ($this->storedToken)();
    $this->client->setServerParameter('REMOTE_ADDR', uniqueTestIp());

    $overLimit = ($this->requestReset)(ucfirst(LIMITED_RESET_EMAIL), 0);

    expect($lastToken)->toBeString()
        ->and($overLimit)->toBe($withinLimit)
        ->and(($this->storedToken)())->toBe($lastToken)
        ->and(($this->retryAfter)('password_reset_request_email', LIMITED_RESET_EMAIL))->toBeBetween($startedAt + 3600, time() + 3601);
});

it('accepts at most ten reset requests per hour from one IP address', function (): void {
    $startedAt = time();
    foreach (range(1, 9) as $number) {
        ($this->requestReset)(sprintf('person%d@example.com', $number), 0);
    }
    $tenthRequest = ($this->requestReset)(LIMITED_RESET_EMAIL, 1);
    $lastToken = ($this->storedToken)();

    foreach (range(1, 3) as $ignored) {
        expect(($this->requestReset)(LIMITED_RESET_EMAIL, 0))->toBe($tenthRequest);
    }
    expect($lastToken)->toBeString()
        ->and(($this->storedToken)())->toBe($lastToken)
        ->and(($this->retryAfter)('password_reset_request_ip', $this->client->getRequest()->getClientIp()))->toBeBetween($startedAt + 3600, time() + 3601);

    $this->client->setServerParameter('REMOTE_ADDR', uniqueTestIp());
    ($this->requestReset)(LIMITED_RESET_EMAIL, 1);

    expect(($this->storedToken)())->not->toBe($lastToken);
});
