<?php

declare(strict_types=1);

use App\Module\Admin\EventSubscriber\TwoFactorExpiredSubscriber;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;

it('subscribes to the expired 2FA step', function (): void {
    expect(TwoFactorExpiredSubscriber::getSubscribedEvents())->toBe([TwoFactorAuthenticationEvents::EXPIRED => 'onExpired']);
});

it('replaces the old authentication error with the notice', function (): void {
    $translator = mock(TranslatorInterface::class);
    $translator->expects('trans')->with('login.two_factor_expired')->andReturn('Please sign in again.');
    $session = new Session(new MockArraySessionStorage());
    $session->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new InvalidTwoFactorCodeException());
    $request = new Request();
    $request->setSession($session);

    new TwoFactorExpiredSubscriber($translator)->onExpired(new TwoFactorAuthenticationEvent($request, mock(TokenInterface::class)));

    expect($session->has(SecurityRequestAttributes::AUTHENTICATION_ERROR))->toBeFalse()
        ->and($session->getFlashBag()->all())->toBe(['warning' => ['Please sign in again.']]);
});
