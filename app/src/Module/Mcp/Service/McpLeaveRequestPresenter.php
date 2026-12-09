<?php

declare(strict_types=1);

namespace App\Module\Mcp\Service;

use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;

class McpLeaveRequestPresenter
{
    /** @return array<string, mixed> */
    public function present(LeaveRequestDTO $request): array
    {
        return [
            'id' => $request->id->toString(),
            'leaveType' => ['id' => $request->leaveType->id->toString(), 'name' => $request->leaveType->name],
            'status' => $request->status->value,
            'startDate' => $request->startDate->format('Y-m-d'),
            'endDate' => $request->endDate->format('Y-m-d'),
            'workDays' => $request->workDays,
        ];
    }
}
