<?php

declare(strict_types=1);

namespace App\Module\Admin\Controller;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\Constants\UserSettings;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Module\Admin\Listener\KeepProfileImageUnlessRemovedListener;
use App\Shared\Enum\RoleEnum;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Service\RoleTranslator;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ImageField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use Ramsey\Uuid\Uuid;
use Psr\Log\LoggerInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AppAbstractCrudController<User>
 */
#[AdminRoute(path: '/my-organization', name: 'app_users')]
class UserCrudController extends AppAbstractCrudController
{
    public function __construct(
        private readonly RoleTranslator $roleTranslator,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly AppSettingsFacadeInterface $appSettingsFacade,
        private readonly UserFacadeInterface $userFacade,
        private readonly TranslatorInterface $translator,
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        $crud->setSearchFields(['firstName', 'lastName', 'email']);

        return $crud
            ->setEntityLabelInSingular('crud.user.label.singular')
            ->setEntityLabelInPlural('crud.user.label.plural')
            ->setPageTitle(Action::INDEX, 'crud.title.user')
            ->setFormOptions(['post_max_size_message' => UserProfileDTO::PROFILE_REQUEST_TOO_LARGE_MESSAGE]);
    }

    public function configureFilters(Filters $filters): Filters
    {
        if (!$this->isAdmin()) {
            return $filters;
        }

        return $filters
            ->add('isActive')
            ->add(ChoiceFilter::new('roles')->setChoices(RoleEnum::getChoices()));
    }

    public function configureActions(Actions $actions): Actions
    {
        $resetPasswordAction = Action::new('resetPassword', 'crud.user.action.reset_password')
            ->linkToUrl(
                fn (User $entity) => $this->urlGenerator->generate('app_user_reset_password', [
                    'id' => $entity->id,
                    '_token' => $this->csrfTokenManager->getToken(sprintf('resetPassword%s', $entity->id))->getValue(),
                ])
            )
            ->setHtmlAttributes(['data-lr-action' => 'resetPassword'])
            ->setIcon('icon-key-round')
            ->addCssClass('btn btn-outline')
            ->displayIf(fn (User $entity) => $this->isAdmin() && $entity->id->toString() !== $this->getUser()->id->toString());

        $resendInvitationAction = Action::new('resendInvitation', 'crud.user.action.resend_invitation')
            ->linkToUrl(
                fn (User $entity) => $this->urlGenerator->generate('app_user_resend_invitation', [
                    'id' => $entity->id,
                    '_token' => $this->csrfTokenManager->getToken(sprintf('resendInvitation%s', $entity->id))->getValue(),
                ])
            )
            ->setHtmlAttributes(['data-lr-action' => 'resendInvitation'])
            ->setIcon('icon-send')
            ->addCssClass('btn btn-outline')
            ->displayIf(fn (User $entity) => $this->isAdmin() && !$entity->isActive && $this->userFacade->hasPendingInvitation($entity->id->toString()));

        $adjustBalanceAction = Action::new('adjustBalance', 'crud.user.action.adjust_balance')
            ->linkToUrl(fn (User $entity) => $this->urlGenerator->generate('app_user_adjust_balance', ['id' => $entity->id]))
            ->setIcon('icon-sliders')
            ->addCssClass('btn btn-outline')
            ->displayIf(fn (User $entity) => $this->isAdmin());

        $balanceHistoryAction = Action::new('balanceHistory', 'crud.user.action.balance_history')
            ->linkToUrl(fn (User $entity) => $this->urlGenerator->generate('app_user_balance_history', ['id' => $entity->id]))
            ->setIcon('icon-receipt')
            ->addCssClass('btn btn-outline')
            ->displayIf(fn (User $entity) => $this->isAdmin());

        return $actions
            ->setPermission(Action::NEW, RoleEnum::Admin->value)
            ->setPermission(Action::DELETE, RoleEnum::Admin->value)
            ->setPermission(Action::EDIT, new Expression(sprintf('"%s" in role_names or "%s" in role_names', RoleEnum::Admin->value, RoleEnum::Manager->value)))
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_DETAIL, $resetPasswordAction)
            ->add(Crud::PAGE_EDIT, $resetPasswordAction)
            ->add(Crud::PAGE_DETAIL, $resendInvitationAction)
            ->add(Crud::PAGE_EDIT, $resendInvitationAction)
            ->add(Crud::PAGE_DETAIL, $adjustBalanceAction)
            ->add(Crud::PAGE_DETAIL, $balanceHistoryAction)
            ->add(Crud::PAGE_EDIT, $balanceHistoryAction);
    }

    public function configureFields(string $pageName): iterable
    {
        yield FormField::addTab('Profile');

        yield FormField::addColumn(3);
        yield ImageField::new('profileImageUrl')
            ->setBasePath('uploads/profile_images')
            ->hideOnForm();
        yield ImageField::new('profileImageUrl')
            ->setBasePath('uploads/profile_images')
            ->setUploadDir('public/uploads/profile_images')
            ->setFormTypeOption('upload_new', fn (UploadedFile $file, string $uploadDir, string $fileName) => $this->userFacade->storeProfileImage($file->getPathname(), $fileName))
            ->setUploadedFileNamePattern('[slug]-[uuid].[extension]')
            ->setFileConstraints(new Assert\Sequentially([
                new Assert\Image(maxSize: UserProfileDTO::PROFILE_IMAGE_MAX_SIZE_MB.'M', mimeTypes: UserProfileDTO::PROFILE_IMAGE_MIME_TYPES, maxPixels: UserProfileDTO::PROFILE_IMAGE_MAX_PIXELS, maxSizeMessage: UserProfileDTO::PROFILE_IMAGE_TOO_LARGE_MESSAGE, uploadIniSizeErrorMessage: UserProfileDTO::PROFILE_IMAGE_TOO_LARGE_MESSAGE, maxPixelsMessage: UserProfileDTO::PROFILE_IMAGE_TOO_MANY_PIXELS_MESSAGE),
                new Assert\Image(detectCorrupted: true, corruptedMessage: UserProfileDTO::PROFILE_IMAGE_NOT_PROCESSABLE_MESSAGE),
            ]))
            ->setHelp(new TranslatableMessage('crud.user_profile.field.profile_image_help', ['%max_size%' => UserProfileDTO::PROFILE_IMAGE_MAX_SIZE_MB], 'admin'))
            ->setHtmlAttributes([
                'data-controller' => 'photo-size-limit',
                'data-action' => 'change->photo-size-limit#check:capture',
                'data-photo-size-limit-max-bytes-value' => UserProfileDTO::PROFILE_IMAGE_MAX_BYTES,
                'data-photo-size-limit-message-value' => $this->translator->trans(UserProfileDTO::PROFILE_IMAGE_TOO_LARGE_MESSAGE, [], 'validators'),
            ])
            ->onlyWhenUpdating();

        yield FormField::addColumn(9);
        yield TextField::new('email');
        yield TextField::new('firstName')->hideWhenCreating();
        yield TextField::new('lastName')->hideWhenCreating();
        yield DateField::new('birthDate')->hideWhenCreating();
        yield BooleanField::new('isActive', 'Status')
            ->renderAsSwitch(false)
            ->onlyOnIndex();

        if ($this->isAdminOrManager()) {
            yield FormField::addTab('Employee of record');

            yield FormField::addColumn(7);
            yield FormField::addFieldset('Absence Balance');
            yield NumberField::new('annualLeaveAllowance')->hideOnIndex();
            yield NumberField::new('currentLeaveBalance')
                ->setHelp('crud.user.help.current_leave_balance')
                ->hideOnIndex()
                ->hideOnForm();
            yield DateField::new('absenceBalanceResetDay')
                ->setHelp('crud.user.help.absence_balance_reset_day')
                ->setDisabled(Crud::PAGE_EDIT === $pageName)
                ->hideOnIndex();

            yield AssociationField::new('manager')
                ->setHelp('The direct manager of this employee.')
                ->hideOnIndex();

            yield FormField::addFieldset('Contract Details');
            yield DateField::new('contractStartedAt')
                ->setColumns(6)
                ->hideOnIndex();
            yield BooleanField::new('hasCelebrateWorkAnniversary')
                ->setHelp('Have the employee enabled work anniversaries celebrations.')
                ->setColumns(6)
                ->hideOnIndex()
                ->setDisabled();

            yield FormField::addColumn(5);
            yield ChoiceField::new('workingDays')
                ->hideOnIndex()
                ->setChoices(UserSettings::WORKING_DAYS)
                ->allowMultipleChoices()
                ->renderExpanded();

            yield ChoiceField::new('roles', 'crud.user.field.roles')
                ->onlyOnIndex()
                ->setChoices(RoleEnum::assignableChoices())
                ->formatValue(fn (mixed $value, User $user): string => $this->escapeAdminText($this->roleTranslator->translate($user->getRoles())));

            if ($this->isAdmin()) {
                yield FormField::addTab('Security')->hideOnDetail();
                yield ChoiceField::new('roles', 'crud.user.field.roles')
                    ->setChoices(RoleEnum::assignableChoices())
                    ->allowMultipleChoices()
                    ->renderExpanded()
                    ->setRequired(false)
                    ->setHelp('crud.user.help.roles')
                    ->hideOnDetail()
                    ->hideOnIndex();

                yield TextField::new('plainPassword')
                    ->onlyWhenUpdating()->setRequired(false);
            }
        }
    }

    public function createEntity(string $entityFqcn): User
    {
        $allowance = $this->appSettingsFacade->defaultAnnualAllowance();

        return new User(
            id: Uuid::uuid4(),
            firstName: '',
            lastName: '',
            email: '',
            password: '',
            annualLeaveAllowance: $allowance,
            currentLeaveBalance: $allowance,
        );
    }

    /**
     * @param EntityDto<User>    $entityDto
     * @param AdminContext<User> $context
     */
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            new KeepProfileImageUnlessRemovedListener($entityDto->getInstance()?->profileImageUrl),
        );

        return $builder;
    }

    /**
     * @param User $entityInstance
     */
    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->ensureBaseRole($entityInstance);

        $ownsTransaction = !$entityManager->getConnection()->isTransactionActive();

        if ($ownsTransaction) {
            $entityManager->beginTransaction();
        }

        try {
            parent::persistEntity($entityManager, $entityInstance);

            $this->userFacade->openInitialLeavePeriod($entityInstance->id->toString(), true);

            if ($ownsTransaction) {
                $entityManager->commit();
            }
        } catch (\Throwable $throwable) {
            if ($ownsTransaction) {
                $entityManager->rollback();
            }

            throw $throwable;
        }
    }

    /**
     * @param User $entityInstance
     */
    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->ensureBaseRole($entityInstance);

        $passwordWasSet = isset($entityInstance->plainPassword);
        if ($passwordWasSet) {
            $entityInstance->password = $this->passwordHasher->hashPassword($entityInstance, $entityInstance->plainPassword);
        }

        parent::updateEntity($entityManager, $entityInstance);

        if ($passwordWasSet) {
            $count = $this->oauthFacade->revokeAllGrantsForUser($entityInstance->id->toString());
            $this->logger->info(sprintf('[OAUTH][REVOKE]: Revoked %d grants after password change.', $count), [
                'user_id' => $entityInstance->id->toString(),
                'count' => $count,
            ]);
        }
    }

    private function ensureBaseRole(User $user): void
    {
        $user->roles = array_values(array_unique([...$user->roles, RoleEnum::User->value]));
    }
}
