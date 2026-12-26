<?php

declare(strict_types=1);

use App\Module\LeaveRequest\Service\LeaveRequestDecisionPolicy;
use App\Shared\Enum\RoleEnum;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;

it('tells whether a user may decide on a request', function (array $roles, string $ownerId, ?string $managerId, bool $expected): void {
    $leaveRequest = LeaveRequestDTOFixture::create([
        'user' => UserDTOFixture::create(['id' => $ownerId, 'managerId' => $managerId]),
    ]);

    expect(new LeaveRequestDecisionPolicy()->canDecide('decider-id', $roles, $leaveRequest))->toBe($expected);
})->with([
    'admin, someone else\'s request' => [[RoleEnum::Admin->value], 'employee-id', null, true],
    'admin, own request' => [[RoleEnum::Admin->value], 'decider-id', null, false],
    'manager, direct report' => [[RoleEnum::Manager->value], 'employee-id', 'decider-id', true],
    'manager, other team' => [[RoleEnum::Manager->value], 'employee-id', 'other-manager-id', false],
    'manager, employee without a manager' => [[RoleEnum::Manager->value], 'employee-id', null, false],
    'manager, own request' => [[RoleEnum::Manager->value], 'decider-id', 'decider-id', false],
    'admin and manager, other team' => [[RoleEnum::Admin->value, RoleEnum::Manager->value], 'employee-id', 'other-manager-id', true],
    'regular user' => [[RoleEnum::User->value], 'employee-id', null, false],
    'relation without the Manager role' => [[RoleEnum::User->value], 'employee-id', 'decider-id', false],
]);
