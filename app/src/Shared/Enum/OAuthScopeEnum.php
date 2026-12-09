<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum OAuthScopeEnum: string
{
    case LeaveRead = 'leave:read';
    case LeaveWrite = 'leave:write';

    /** @return list<self> */
    public static function fromSpaceSeparated(string $scope): array
    {
        $scopes = [];
        foreach (array_unique(array_filter(explode(' ', trim($scope)), static fn (string $value): bool => '' !== $value)) as $value) {
            $scopes[] = self::from($value);
        }

        return $scopes;
    }

    /** @param list<self> $scopes */
    public static function toSpaceSeparated(array $scopes): string
    {
        return implode(' ', array_map(static fn (self $scope): string => $scope->value, $scopes));
    }
}
