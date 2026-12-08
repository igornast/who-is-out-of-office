<?php

declare(strict_types=1);

use App\Infrastructure\Slack\Repository\SlackAdminTokenRepositoryInterface;
use App\Infrastructure\Slack\UseCase\Query\HasSlackAdminTokenQueryHandler;

beforeEach(function (): void {
    $this->repository = mock(SlackAdminTokenRepositoryInterface::class);
    $this->handler = new HasSlackAdminTokenQueryHandler($this->repository);
});

it('returns true when an admin token exists', function (): void {
    $this->repository->expects('hasToken')->once()->andReturnTrue();

    expect($this->handler->handle())->toBeTrue();
});

it('returns false when no admin token exists', function (): void {
    $this->repository->expects('hasToken')->once()->andReturnFalse();

    expect($this->handler->handle())->toBeFalse();
});
