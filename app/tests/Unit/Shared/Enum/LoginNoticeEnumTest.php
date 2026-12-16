<?php

declare(strict_types=1);

use App\Shared\Enum\LoginNoticeEnum;

it('maps the invalid invitation notice to its translation key', function (): void {
    expect(LoginNoticeEnum::InvalidInvitation->translationKey())->toBe('invitation.invalid_link');
});
