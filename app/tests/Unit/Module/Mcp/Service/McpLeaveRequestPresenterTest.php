<?php

declare(strict_types=1);

use App\Module\Mcp\Service\McpLeaveRequestPresenter;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\DTO\LeaveRequest\LeaveRequestTypeDTO;
use App\Shared\DTO\UserDTO;
use App\Shared\Enum\LeaveRequestStatusEnum;
use Ramsey\Uuid\Uuid;

it('presents a leave request without exposing its owner', function (): void {
    $request = new LeaveRequestDTO(
        id: Uuid::fromString('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
        workDays: 3,
        leaveType: new LeaveRequestTypeDTO(
            id: Uuid::fromString('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            isAffectingBalance: true,
            name: 'Annual leave',
            backgroundColor: '#fff',
            borderColor: '#000',
            textColor: '#000',
            icon: 'sun',
        ),
        status: LeaveRequestStatusEnum::Pending,
        startDate: new DateTimeImmutable('2026-06-15'),
        endDate: new DateTimeImmutable('2026-06-17'),
        user: new UserDTO(
            id: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
            firstName: 'John',
            lastName: 'Doe',
            email: 'john@example.test',
            roles: [],
            workingDays: [],
            annualLeaveAllowance: 20,
            currentLeaveBalance: 10,
            isActive: true,
            createdAt: new DateTimeImmutable('2026-01-01'),
        ),
    );

    expect(new McpLeaveRequestPresenter()->present($request))->toBe([
        'id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'leaveType' => ['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'name' => 'Annual leave'],
        'status' => 'pending',
        'startDate' => '2026-06-15',
        'endDate' => '2026-06-17',
        'workDays' => 3,
    ]);
});
