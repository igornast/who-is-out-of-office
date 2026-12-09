<?php

declare(strict_types=1);

namespace App\Module\OAuth\Service;

use App\Module\OAuth\DTO\AuthorizationRequestDTO;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class PendingAuthorizationStore
{
    private const string SESSION_INDEX = 'oauth.pending.index';
    private const string SESSION_PREFIX = 'oauth.pending.';
    private const int TTL_SECONDS = 600;
    private const int MAX_ENTRIES = 5;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function put(SessionInterface $session, AuthorizationRequestDTO $request): string
    {
        $ids = $this->readIds($session);
        $now = $this->now();
        foreach ($ids as $id) {
            $entry = $session->get(self::SESSION_PREFIX.$id);
            if (!is_array($entry) || !isset($entry['request'], $entry['expires_at'])) {
                $ids = array_values(array_diff($ids, [$id]));
                continue;
            }
            if ($entry['expires_at'] <= $now) {
                $session->remove(self::SESSION_PREFIX.$id);
                $ids = array_values(array_diff($ids, [$id]));
            }
        }
        while (count($ids) >= self::MAX_ENTRIES) {
            $oldest = $ids[0];
            array_shift($ids);
            $session->remove(self::SESSION_PREFIX.$oldest);
        }

        $id = bin2hex(random_bytes(16));
        $session->set(self::SESSION_PREFIX.$id, ['request' => $request, 'expires_at' => $now + self::TTL_SECONDS]);
        $ids[] = $id;
        $session->set(self::SESSION_INDEX, $ids);

        return $id;
    }

    public function take(SessionInterface $session, string $requestId): ?AuthorizationRequestDTO
    {
        $entry = $session->get(self::SESSION_PREFIX.$requestId);
        $session->remove(self::SESSION_PREFIX.$requestId);
        $ids = array_values(array_diff($this->readIds($session), [$requestId]));
        $session->set(self::SESSION_INDEX, $ids);
        if (!is_array($entry) || !isset($entry['request'], $entry['expires_at']) || $entry['expires_at'] <= $this->now() || !$entry['request'] instanceof AuthorizationRequestDTO) {
            return null;
        }

        return $entry['request'];
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** @return list<string> */
    private function readIds(SessionInterface $session): array
    {
        $entries = $session->get(self::SESSION_INDEX, []);

        if (!is_array($entries)) {
            return [];
        }

        $ids = [];
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                $ids[] = $entry;
            }
        }

        return $ids;
    }
}
