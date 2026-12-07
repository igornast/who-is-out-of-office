<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\Listener\KeepProfileImageUnlessRemovedListener;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\Model\FileUploadState;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Form\FormConfigInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\File;

function keepProfileImageUser(?string $profileImageUrl): User
{
    return new User(
        id: Uuid::uuid4(),
        firstName: 'Photo',
        lastName: 'User',
        email: 'photo-user@example.com',
        password: 'password',
        profileImageUrl: $profileImageUrl,
    );
}

function keepProfileImageEvent(User $user, FileUploadState $state, bool $hasPhotoField = true): FormEvent
{
    $form = mock(FormInterface::class);
    $form->allows('has')->with('profileImageUrl')->andReturn($hasPhotoField);

    if (!$hasPhotoField) {
        $form->shouldNotReceive('get');

        return new FormEvent($form, $user);
    }

    $field = mock(FormInterface::class);
    $config = mock(FormConfigInterface::class);
    $config->allows('getAttribute')->with('state')->andReturn($state);
    $field->allows('getConfig')->andReturn($config);
    $form->allows('get')->with('profileImageUrl')->andReturn($field);

    return new FormEvent($form, $user);
}

it('restores the stored photo when the field came back empty without a removal', function (): void {
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, new FileUploadState());

    new KeepProfileImageUnlessRemovedListener('https://example.com/a.png')($event);

    expect($user->profileImageUrl)->toBe('https://example.com/a.png');
});

it('clears the photo when a stored file was removed', function (): void {
    $file = new File('/uploads/a.jpg', false);
    $state = new FileUploadState();
    $state->setCurrentFiles([$file]);
    $state->setDeletedFiles(['a.jpg']);
    $state->setRemovedFiles([$file]);
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, $state);

    new KeepProfileImageUnlessRemovedListener('a.jpg')($event);

    expect($user->profileImageUrl)->toBeNull();
});

it('clears the photo when the delete checkbox removed the stored file', function (): void {
    $state = new FileUploadState();
    $state->setCurrentFiles([new File('/uploads/a.jpg', false)]);
    $state->setDelete(true);
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, $state);

    new KeepProfileImageUnlessRemovedListener('a.jpg')($event);

    expect($user->profileImageUrl)->toBeNull();
});

it('restores the stored photo when the delete checkbox came without a stored file', function (): void {
    $state = new FileUploadState();
    $state->setDelete(true);
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, $state);

    new KeepProfileImageUnlessRemovedListener('https://example.com/a.png')($event);

    expect($user->profileImageUrl)->toBe('https://example.com/a.png');
});

it('restores the stored photo when a deleted name matched no stored file', function (): void {
    $state = new FileUploadState();
    $state->setDeletedFiles(['other.jpg']);
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, $state);

    new KeepProfileImageUnlessRemovedListener('https://example.com/a.png')($event);

    expect($user->profileImageUrl)->toBe('https://example.com/a.png');
});

it('keeps a newly uploaded photo', function (): void {
    $file = new File('/uploads/a.jpg', false);
    $state = new FileUploadState();
    $state->setRemovedFiles([$file]);
    $user = keepProfileImageUser('new.jpg');
    $event = keepProfileImageEvent($user, $state);

    new KeepProfileImageUnlessRemovedListener('a.jpg')($event);

    expect($user->profileImageUrl)->toBe('new.jpg');
});

it('leaves the photo empty when none was stored', function (): void {
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, new FileUploadState());

    new KeepProfileImageUnlessRemovedListener(null)($event);

    expect($user->profileImageUrl)->toBeNull();
});

it('leaves the user alone when the form has no photo field', function (): void {
    $user = keepProfileImageUser(null);
    $event = keepProfileImageEvent($user, new FileUploadState(), false);

    new KeepProfileImageUnlessRemovedListener('a.jpg')($event);

    expect($user->profileImageUrl)->toBeNull();
});

it('leaves the form data alone when it is not a user', function (): void {
    $form = mock(FormInterface::class);
    $event = new FormEvent($form, null);

    new KeepProfileImageUnlessRemovedListener('a.jpg')($event);

    expect($event->getData())->toBeNull();
});

it('keeps a newly uploaded photo over a stored remote URL', function (): void {
    $user = keepProfileImageUser('new.jpg');
    $event = keepProfileImageEvent($user, new FileUploadState());

    new KeepProfileImageUnlessRemovedListener('https://example.com/a.png')($event);

    expect($user->profileImageUrl)->toBe('new.jpg');
});
