<?php

declare(strict_types=1);

use App\Module\LeaveRequest\Service\LeaveRequestDecisionPolicy;
use App\Module\LeaveRequest\UseCase\Query\CanDecideLeaveRequestQueryHandler;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;

it('returns what the decision policy says about the user and the request', function (bool $decision): void {
    $user = UserDTOFixture::create();
    $leaveRequest = LeaveRequestDTOFixture::create();

    $decisionPolicy = mock(LeaveRequestDecisionPolicy::class);
    $decisionPolicy
        ->expects('canDecide')
        ->once()
        ->with($user->id, $user->roles, $leaveRequest)
        ->andReturn($decision);

    $handler = new CanDecideLeaveRequestQueryHandler($decisionPolicy);

    expect($handler->handle($user, $leaveRequest))->toBe($decision);
})->with([
    'allowed' => [true],
    'not allowed' => [false],
]);
