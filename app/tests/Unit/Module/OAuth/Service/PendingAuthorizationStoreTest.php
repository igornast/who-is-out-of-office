<?php

declare(strict_types=1);

use App\Module\OAuth\DTO\AuthorizationRequestDTO;
use App\Module\OAuth\Service\PendingAuthorizationStore;
use App\Shared\Enum\OAuthScopeEnum;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Clock\MockClock;

beforeEach(function (): void {
    $this->pendingAuthorization = new AuthorizationRequestDTO('client', 'Client', 'https://client.example/cb', str_repeat('a', 43), [OAuthScopeEnum::LeaveRead], 'https://whoisooo.test/mcp');
});

it('stores and takes a pending authorization once', function (): void {
    $session = new Session(new MockArraySessionStorage());
    $store = new PendingAuthorizationStore(new MockClock(new DateTimeImmutable('2026-01-01 00:00:00')));
    $requestId = $store->put($session, $this->pendingAuthorization);

    expect($store->take($session, $requestId))->toEqual($this->pendingAuthorization)
        ->and($store->take($session, $requestId))->toBeNull();
});

it('drops expired entries and caps pending authorizations at five', function (): void {
    $session = new Session(new MockArraySessionStorage());
    $clock = new MockClock(new DateTimeImmutable('2026-01-01 00:00:00'));
    $store = new PendingAuthorizationStore($clock);
    $ids = [];
    for ($i = 0; $i < 6; ++$i) {
        $ids[] = $store->put($session, $this->pendingAuthorization);
    }

    expect($store->take($session, $ids[0]))->toBeNull()
        ->and($store->take($session, $ids[1]))->not->toBeNull()
        ->and($store->take($session, $ids[5]))->not->toBeNull();
});

it('expires entries after ten minutes and expired entries do not count toward the cap', function (): void {
    $session = new Session(new MockArraySessionStorage());
    $clock = new MockClock(new DateTimeImmutable('2026-01-01 00:00:00'));
    $store = new PendingAuthorizationStore($clock);
    for ($i = 0; $i < 5; ++$i) {
        $store->put($session, $this->pendingAuthorization);
    }
    $clock->sleep(601);

    $liveId = $store->put($session, $this->pendingAuthorization);

    expect($session->get('oauth.pending.index'))->toEqual([$liveId])
        ->and($store->take($session, $liveId))->toEqual($this->pendingAuthorization);
});

it('applies the pending authorization TTL boundary', function (int $seconds, bool $isLive): void {
    $session = new Session(new MockArraySessionStorage());
    $clock = new MockClock(new DateTimeImmutable('2026-01-01 00:00:00'));
    $store = new PendingAuthorizationStore($clock);
    $requestId = $store->put($session, $this->pendingAuthorization);
    $clock->sleep($seconds);

    expect(null !== $store->take($session, $requestId))->toBe($isLive);
})->with([
    '599 seconds' => [599, true],
    '600 seconds' => [600, false],
    '601 seconds' => [601, false],
]);

it('removes malformed pending entries while writing a new authorization', function (): void {
    $session = new Session(new MockArraySessionStorage());
    $expiredId = 'expired';
    $session->set('oauth.pending.index', ['malformed', $expiredId]);
    $session->set('oauth.pending.malformed', 'garbage');
    $session->set('oauth.pending.'.$expiredId, ['request' => $this->pendingAuthorization, 'expires_at' => (new DateTimeImmutable('2026-01-01 00:00:00'))->getTimestamp() - 1]);
    $store = new PendingAuthorizationStore(new MockClock(new DateTimeImmutable('2026-01-01 00:00:00')));

    $requestId = $store->put($session, $this->pendingAuthorization);

    expect($session->get('oauth.pending.index'))->toBe([$requestId]);
});

it('treats a non-array pending index as empty', function (): void {
    $session = new Session(new MockArraySessionStorage());
    $session->set('oauth.pending.index', 'malformed');
    $store = new PendingAuthorizationStore(new MockClock(new DateTimeImmutable('2026-01-01 00:00:00')));

    expect($store->take($session, 'some-id'))->toBeNull()
        ->and($session->get('oauth.pending.index'))->toBe([]);
});
