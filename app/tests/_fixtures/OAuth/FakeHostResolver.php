<?php

declare(strict_types=1);

namespace App\Tests\_fixtures\OAuth;

use App\Infrastructure\OAuth\HostResolverInterface;
use Psr\Clock\ClockInterface;

class FakeHostResolver implements HostResolverInterface
{
    /** @var array<string, array{ips: list<string>, delay: float}> */
    private array $answers = [];

    public function __construct(private readonly ?ClockInterface $clock = null)
    {
    }

    /** @param list<string> $ips */
    public function answer(string $host, array $ips, float $delaySeconds = 0.0): void
    {
        $this->answers[$host] = ['ips' => $ips, 'delay' => $delaySeconds];
    }

    public function resolve(string $host): array
    {
        $answer = $this->answers[$host] ?? ['ips' => ['1.1.1.1'], 'delay' => 0.0];
        if ($answer['delay'] > 0.0 && null !== $this->clock) {
            $this->clock->sleep($answer['delay']);
        }

        return $answer['ips'];
    }
}
