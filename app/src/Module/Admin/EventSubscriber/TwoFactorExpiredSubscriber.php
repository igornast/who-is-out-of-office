<?php

declare(strict_types=1);

namespace App\Module\Admin\EventSubscriber;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;

class TwoFactorExpiredSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [TwoFactorAuthenticationEvents::EXPIRED => 'onExpired'];
    }

    public function onExpired(TwoFactorAuthenticationEvent $event): void
    {
        $session = $event->getRequest()->getSession();
        $session->remove(SecurityRequestAttributes::AUTHENTICATION_ERROR);

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $this->translator->trans('login.two_factor_expired'));
        }
    }
}
