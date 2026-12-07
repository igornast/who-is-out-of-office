<?php

declare(strict_types=1);

namespace App\Module\Admin\Listener;

use App\Infrastructure\Doctrine\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\Model\FileUploadState;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormInterface;

class KeepProfileImageUnlessRemovedListener
{
    private const string PROFILE_IMAGE_FIELD = 'profileImageUrl';

    public function __construct(private readonly ?string $storedProfileImageUrl)
    {
    }

    public function __invoke(FormEvent $event): void
    {
        $user = $event->getData();

        if (!$user instanceof User) {
            return;
        }

        $form = $event->getForm();

        if (!$form->has(self::PROFILE_IMAGE_FIELD)) {
            return;
        }

        if (null === $this->storedProfileImageUrl || '' === $this->storedProfileImageUrl) {
            return;
        }

        if (null !== $user->profileImageUrl && '' !== $user->profileImageUrl) {
            return;
        }

        if ($this->isStoredFileRemoved($form->get(self::PROFILE_IMAGE_FIELD))) {
            return;
        }

        $user->profileImageUrl = $this->storedProfileImageUrl;
    }

    private function isStoredFileRemoved(FormInterface $field): bool
    {
        $state = $field->getConfig()->getAttribute('state');

        return $state instanceof FileUploadState
            && ([] !== $state->getRemovedFiles() || ($state->isDelete() && $state->hasCurrentFiles()));
    }
}
