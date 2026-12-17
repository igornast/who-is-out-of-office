<?php

declare(strict_types=1);

use App\Shared\Enum\PasswordResetNoticeEnum;

it('maps the invalid link notice to its translation key', function (): void {
    expect(PasswordResetNoticeEnum::InvalidLink->translationKey())->toBe('password_reset.reset.error');
});
