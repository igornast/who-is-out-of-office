<?php

declare(strict_types=1);

use App\Module\OAuth\Service\OAuthUserEligibility;
use App\Shared\DTO\UserDTO;
use App\Shared\Facade\UserFacadeInterface;

function eligibilityUser(bool $active = true): UserDTO
{
    return new UserDTO('user', 'Test', 'User', 'test@example.com', [], [], 20, 20, $active, new DateTimeImmutable());
}

it('accepts active users without pending invitations', function (): void {
    $facade = mock(UserFacadeInterface::class);
    $facade->expects('getUser')->with('user')->andReturn(eligibilityUser());
    $facade->expects('hasPendingInvitation')->with('user')->andReturnFalse();

    expect((new OAuthUserEligibility($facade))->isEligible('user'))->toBeTrue();
});

it('rejects inactive, invited and unknown users', function (): void {
    $facade = mock(UserFacadeInterface::class);
    $facade->expects('getUser')->with('inactive')->andReturn(eligibilityUser(false));
    $facade->expects('getUser')->with('invited')->andReturn(eligibilityUser());
    $facade->expects('hasPendingInvitation')->with('invited')->andReturnTrue();
    $facade->expects('getUser')->with('unknown')->andReturnNull();
    $service = new OAuthUserEligibility($facade);

    expect($service->isEligible('inactive'))->toBeFalse()
        ->and($service->isEligible('invited'))->toBeFalse()
        ->and($service->isEligible('unknown'))->toBeFalse();
});
