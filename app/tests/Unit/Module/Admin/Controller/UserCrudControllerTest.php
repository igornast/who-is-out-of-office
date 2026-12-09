<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\Controller\UserCrudController;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Tests\_fixtures\ProfilePhotoFixture;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Service\RoleTranslator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\ImageField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;

beforeEach(function (): void {
    $this->roleTranslator = mock(RoleTranslator::class);
    $this->passwordHasher = mock(UserPasswordHasherInterface::class);
    $this->urlGenerator = mock(UrlGeneratorInterface::class);
    $this->csrfTokenManager = mock(CsrfTokenManagerInterface::class);
    $this->appSettingsFacade = mock(AppSettingsFacadeInterface::class);
    $this->userFacade = mock(UserFacadeInterface::class);
    $this->oauthFacade = mock(OAuthFacadeInterface::class);
    $this->logger = mock(LoggerInterface::class);
    $this->translator = mock(TranslatorInterface::class);
});

function adminProfilePhotoUploadField(UserCrudController $controller): ImageField
{
    foreach ($controller->configureFields(Crud::PAGE_EDIT) as $field) {
        if ($field instanceof ImageField && null !== $field->getAsDto()->getCustomOption(ImageField::OPTION_UPLOAD_DIR)) {
            return $field;
        }
    }

    throw new RuntimeException('Admin profile photo upload field not found.');
}

it('limits admin profile photo uploads like the profile page', function (): void {
    $this->translator->allows('trans')->andReturn('');
    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $uploadField = adminProfilePhotoUploadField($controller);

    $constraints = $uploadField->getAsDto()->getCustomOption(ImageField::OPTION_FILE_CONSTRAINTS);
    $sequentially = array_find($constraints, fn (mixed $constraint): bool => $constraint instanceof Assert\Sequentially);
    $imageConstraint = $sequentially?->constraints[0];
    $decodeConstraint = $sequentially?->constraints[1];

    expect($imageConstraint)->toBeInstanceOf(Assert\Image::class)
        ->and($imageConstraint->maxSize)->toBe(UserProfileDTO::PROFILE_IMAGE_MAX_BYTES)
        ->and($imageConstraint->mimeTypes)->toBe(UserProfileDTO::PROFILE_IMAGE_MIME_TYPES)
        ->and($imageConstraint->maxSizeMessage)->toBe(UserProfileDTO::PROFILE_IMAGE_TOO_LARGE_MESSAGE)
        ->and($imageConstraint->uploadIniSizeErrorMessage)->toBe(UserProfileDTO::PROFILE_IMAGE_TOO_LARGE_MESSAGE)
        ->and($imageConstraint->maxPixels)->toBe(UserProfileDTO::PROFILE_IMAGE_MAX_PIXELS)
        ->and($imageConstraint->maxPixelsMessage)->toBe(UserProfileDTO::PROFILE_IMAGE_TOO_MANY_PIXELS_MESSAGE)
        ->and($decodeConstraint)->toBeInstanceOf(Assert\Image::class)
        ->and($decodeConstraint->detectCorrupted)->toBeTrue()
        ->and($decodeConstraint->corruptedMessage)->toBe(UserProfileDTO::PROFILE_IMAGE_NOT_PROCESSABLE_MESSAGE);
});

it('stores admin photo uploads through the user facade', function (): void {
    $this->translator->allows('trans')->andReturn('');
    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );
    $file = new UploadedFile(ProfilePhotoFixture::jpeg(10, 10), 'me.jpg', 'image/jpeg', null, true);
    $this->userFacade->expects('storeProfileImage')->once()->with($file->getPathname(), 'me-uuid.jpg');

    $uploadNew = adminProfilePhotoUploadField($controller)->getAsDto()->getFormTypeOption('upload_new');
    $uploadNew($file, '/any/dir/', 'me-uuid.jpg');
});

it('tells the admin the photo limit and checks it in the browser', function (): void {
    $this->translator->allows('trans')
        ->with(UserProfileDTO::PROFILE_IMAGE_TOO_LARGE_MESSAGE, [], 'validators')
        ->andReturn('This photo is too large. The maximum size is 15 MB.');
    $field = adminProfilePhotoUploadField(new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    ))->getAsDto();
    $help = $field->getHelp();

    expect($help)->toBeInstanceOf(TranslatableMessage::class)
        ->and($help->getMessage())->toBe('crud.user_profile.field.profile_image_help')
        ->and($help->getParameters())->toBe(['%max_size%' => UserProfileDTO::PROFILE_IMAGE_MAX_SIZE_MB])
        ->and($help->getDomain())->toBe('admin')
        ->and($field->getFormTypeOption('attr'))->toMatchArray([
            'data-controller' => 'photo-size-limit',
            'data-action' => 'change->photo-size-limit#check:capture',
            'data-photo-size-limit-max-bytes-value' => UserProfileDTO::PROFILE_IMAGE_MAX_BYTES,
            'data-photo-size-limit-message-value' => 'This photo is too large. The maximum size is 15 MB.',
        ])
        ->and($field->getFormTypeOption('attr'))->not->toHaveKey('data-photo-size-limit-errors-id-value');
});

it('names the limit when the whole admin request is too large', function (): void {
    $crudDto = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    )->configureCrud(Crud::new())->getAsDto();

    expect($crudDto->getEditFormOptions()->get('post_max_size_message'))->toBe(UserProfileDTO::PROFILE_REQUEST_TOO_LARGE_MESSAGE)
        ->and($crudDto->getNewFormOptions()->get('post_max_size_message'))->toBe(UserProfileDTO::PROFILE_REQUEST_TOO_LARGE_MESSAGE);
});

it('uses defaultAnnualAllowance from settings when creating a new user', function (): void {
    $this->appSettingsFacade->allows('defaultAnnualAllowance')->andReturn(30);

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $user = $controller->createEntity(User::class);

    expect($user)->toBeInstanceOf(User::class)
        ->and($user->annualLeaveAllowance)->toBe(30)
        ->and($user->currentLeaveBalance)->toBe(30);
});

it('persists a new user and opens its initial period atomically', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(false);
    $entityManager->expects('beginTransaction')->once();
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->with($user->id->toString(), true);
    $entityManager->expects('commit')->once();
    $entityManager->expects('rollback')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->persistEntity($entityManager, $user);
});

it('adds the user role to an administrator before persisting', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
        roles: [RoleEnum::Admin->value],
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(false);
    $entityManager->expects('beginTransaction')->once();
    $entityManager->expects('persist')->once()->with(Mockery::on(
        fn (User $persistedUser): bool => $persistedUser === $user
            && $persistedUser->roles === [RoleEnum::Admin->value, RoleEnum::User->value]
    ));
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->with($user->id->toString(), true);
    $entityManager->expects('commit')->once();
    $entityManager->expects('rollback')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->persistEntity($entityManager, $user);

    expect($user->roles)->toBe([RoleEnum::Admin->value, RoleEnum::User->value]);
});

it('stores only the user role when no role was selected for a new user', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
        roles: [],
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(false);
    $entityManager->expects('beginTransaction')->once();
    $entityManager->expects('persist')->once()->with(Mockery::on(
        fn (User $persistedUser): bool => $persistedUser === $user
            && $persistedUser->roles === [RoleEnum::User->value]
    ));
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->with($user->id->toString(), true);
    $entityManager->expects('commit')->once();
    $entityManager->expects('rollback')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->persistEntity($entityManager, $user);

    expect($user->roles)->toBe([RoleEnum::User->value]);
});

it('stores only the user role when every checkbox was cleared on update', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
        profileImageUrl: 'a.png',
        roles: [],
    );
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('persist')->once()->with(Mockery::on(
        fn (User $persistedUser): bool => $persistedUser === $user
            && $persistedUser->roles === [RoleEnum::User->value]
    ));
    $entityManager->expects('flush')->once();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->updateEntity($entityManager, $user);

    expect($user->roles)->toBe([RoleEnum::User->value]);
});

it('does not duplicate the user role on update', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
        profileImageUrl: 'a.png',
        roles: [RoleEnum::User->value, RoleEnum::Manager->value, RoleEnum::User->value],
    );
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->updateEntity($entityManager, $user);

    expect($user->roles)->toBe([RoleEnum::User->value, RoleEnum::Manager->value]);
});

it('keeps the stored roles a plain list when a duplicate comes before the user role on update', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
        profileImageUrl: 'a.png',
        roles: [RoleEnum::Admin->value, RoleEnum::Admin->value, RoleEnum::Manager->value],
    );
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->updateEntity($entityManager, $user);

    expect($user->roles)->toBe([RoleEnum::Admin->value, RoleEnum::Manager->value, RoleEnum::User->value])
        ->and(array_is_list($user->roles))->toBeTrue();
});

it('schedules the first balance reset for 1 January next year when creating a new user', function (): void {
    $this->appSettingsFacade->allows('defaultAnnualAllowance')->andReturn(30);

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $user = $controller->createEntity(User::class);

    expect($user->absenceBalanceResetDay->format('Y-m-d'))->toBe(sprintf('%d-01-01', (int) date('Y') + 1))
        ->and($user->absenceBalanceResetDay > new DateTimeImmutable('today'))->toBeTrue();
});

it('rolls back the user insert when initial period creation fails', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(false);
    $entityManager->expects('beginTransaction')->once();
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->andThrow(new RuntimeException('boom'));
    $entityManager->expects('commit')->never();
    $entityManager->expects('rollback')->once();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    expect(fn () => $controller->persistEntity($entityManager, $user))->toThrow(RuntimeException::class, 'boom');
});

it('joins an existing transaction without committing it', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(true);
    $entityManager->expects('beginTransaction')->never();
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->with($user->id->toString(), true);
    $entityManager->expects('commit')->never();
    $entityManager->expects('rollback')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->persistEntity($entityManager, $user);
});

it('adds the user role before joining an existing transaction', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
        roles: [RoleEnum::Manager->value],
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(true);
    $entityManager->expects('beginTransaction')->never();
    $entityManager->expects('persist')->once()->with(Mockery::on(
        fn (User $persistedUser): bool => $persistedUser === $user
            && $persistedUser->roles === [RoleEnum::Manager->value, RoleEnum::User->value]
    ));
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->with($user->id->toString(), true);
    $entityManager->expects('commit')->never();
    $entityManager->expects('rollback')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->persistEntity($entityManager, $user);

    expect($user->roles)->toBe([RoleEnum::Manager->value, RoleEnum::User->value]);
});

it('leaves rollback to the owner of an existing transaction', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'New',
        lastName: 'User',
        email: 'new@example.com',
        password: 'password',
    );
    $connection = mock(Connection::class);
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('getConnection')->once()->andReturn($connection);
    $connection->expects('isTransactionActive')->once()->andReturn(true);
    $entityManager->expects('beginTransaction')->never();
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();
    $this->userFacade->expects('openInitialLeavePeriod')->once()->andThrow(new RuntimeException('boom'));
    $entityManager->expects('commit')->never();
    $entityManager->expects('rollback')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    expect(fn () => $controller->persistEntity($entityManager, $user))->toThrow(RuntimeException::class, 'boom');
});

it('revokes OAuth grants and logs the count after an admin sets a password', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'Target',
        lastName: 'User',
        email: 'target@example.com',
        password: 'old-password',
        profileImageUrl: 'a.png',
        plainPassword: 'new-password',
    );
    $entityManager = mock(EntityManagerInterface::class);
    $this->passwordHasher->expects('hashPassword')->once()->with($user, 'new-password')->andReturn('new-hash');
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();
    $this->oauthFacade->expects('revokeAllGrantsForUser')->once()->with($user->id->toString())->andReturn(3);
    $this->logger->expects('info')->once()->with('[OAUTH][REVOKE]: Revoked 3 grants after password change.', [
        'user_id' => $user->id->toString(),
        'count' => 3,
    ]);

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->updateEntity($entityManager, $user);
});

it('does not revoke OAuth grants when an admin does not set a password', function (): void {
    $user = new User(
        id: Ramsey\Uuid\Uuid::uuid4(),
        firstName: 'Target',
        lastName: 'User',
        email: 'target@example.com',
        password: 'old-password',
        profileImageUrl: 'a.png',
    );
    $entityManager = mock(EntityManagerInterface::class);
    $entityManager->expects('persist')->once()->with($user);
    $entityManager->expects('flush')->once();
    $this->oauthFacade->expects('revokeAllGrantsForUser')->never();
    $this->logger->expects('info')->never();

    $controller = new UserCrudController(
        roleTranslator: $this->roleTranslator,
        passwordHasher: $this->passwordHasher,
        urlGenerator: $this->urlGenerator,
        csrfTokenManager: $this->csrfTokenManager,
        appSettingsFacade: $this->appSettingsFacade,
        userFacade: $this->userFacade,
        translator: $this->translator,
        oauthFacade: $this->oauthFacade,
        logger: $this->logger,
    );

    $controller->updateEntity($entityManager, $user);
});
