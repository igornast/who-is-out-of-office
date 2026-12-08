<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Module\Admin\Form\UserProfileType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\OptionsResolver;

it('configures data_class as UserProfileDTO with admin translation domain', function (): void {
    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);

    $resolved = $resolver->resolve();

    expect($resolved['data_class'])->toBe(UserProfileDTO::class)
        ->and($resolved['translation_domain'])->toBe('admin')
        ->and($resolved['post_max_size_message'])->toBe(UserProfileDTO::PROFILE_REQUEST_TOO_LARGE_MESSAGE)
        ->and($resolved)->toHaveKey('current_holiday_calendar')
        ->and($resolved['current_holiday_calendar'])->toBeNull();
});

it('adds all expected fields with correct types', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = ['type' => $type, 'options' => $options];

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields)->toHaveCount(12)
        ->and($fields['firstName']['type'])->toBe(TextType::class)
        ->and($fields['lastName']['type'])->toBe(TextType::class)
        ->and($fields['workingDays']['type'])->toBe(ChoiceType::class)
        ->and($fields['holidayCalendar']['type'])->toBe(EntityType::class)
        ->and($fields['subdivisionCode']['type'])->toBe(TextType::class)
        ->and($fields['birthDate']['type'])->toBe(DateType::class)
        ->and($fields['contractStartedAt']['type'])->toBe(DateType::class)
        ->and($fields['absenceBalanceResetDay']['type'])->toBe(DateType::class)
        ->and($fields['hasCelebrateWorkAnniversary']['type'])->toBe(CheckboxType::class)
        ->and($fields['isEmailNotificationsEnabled']['type'])->toBe(CheckboxType::class)
        ->and($fields['profileImageFile']['type'])->toBe(FileType::class)
        ->and($fields['removeProfileImage']['type'])->toBe(HiddenType::class);
});

it('workingDays is expanded multiple choice', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['workingDays']['expanded'])->toBeTrue()
        ->and($fields['workingDays']['multiple'])->toBeTrue()
        ->and($fields['workingDays']['required'])->toBeTrue();
});

it('contractStartedAt and absenceBalanceResetDay are disabled', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['contractStartedAt']['disabled'])->toBeTrue()
        ->and($fields['absenceBalanceResetDay']['disabled'])->toBeTrue();
});

it('firstName and lastName turn a blank value into an empty string', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['firstName']['empty_data'])->toBe('')
        ->and($fields['lastName']['empty_data'])->toBe('');
});

it('profileImageFile and removeProfileImage are not required', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['profileImageFile']['required'])->toBeFalse()
        ->and($fields['removeProfileImage']['required'])->toBeFalse();
});

it('holidayCalendar is optional', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['holidayCalendar'])->toHaveKey('required')
        ->and($fields['holidayCalendar']['required'])->toBeFalse();
});

it('holidayCalendar lists active calendars and the current calendar even when inactive', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $calendar = new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'DE', countryName: 'Germany', isActive: false);
    $formType->buildForm($builder, $resolver->resolve(['current_holiday_calendar' => $calendar]));

    $repository = mock(EntityRepository::class);
    $repository->expects('createQueryBuilder')->with('c')->andReturn(
        new QueryBuilder(mock(EntityManagerInterface::class))->select('c')->from(HolidayCalendar::class, 'c')
    );
    $queryBuilder = $fields['holidayCalendar']['query_builder']($repository);

    expect($queryBuilder->getDQL())->toContain('WHERE c.isActive = :active OR c.id = :currentCalendarId')
        ->and($queryBuilder->getDQL())->toContain('ORDER BY c.countryName ASC')
        ->and($queryBuilder->getParameter('active')->getValue())->toBeTrue()
        ->and($queryBuilder->getParameter('currentCalendarId')->getValue())->toBe($calendar->id->toString());
});

it('holidayCalendar lists only active calendars when the user has none', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve(['current_holiday_calendar' => null]));

    $repository = mock(EntityRepository::class);
    $repository->expects('createQueryBuilder')->with('c')->andReturn(
        new QueryBuilder(mock(EntityManagerInterface::class))->select('c')->from(HolidayCalendar::class, 'c')
    );
    $queryBuilder = $fields['holidayCalendar']['query_builder']($repository);

    expect($queryBuilder->getDQL())->toContain('WHERE c.isActive = :active OR c.id = :currentCalendarId')
        ->and($queryBuilder->getParameter('currentCalendarId')->getValue())->toBeNull();
});

it('enables Slack help texts by default', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $resolved = $resolver->resolve();
    $formType->buildForm($builder, $resolved);

    expect($resolved['slack_enabled'])->toBeTrue()
        ->and($fields['birthDate']['help'])->toBe('crud.user_profile.field.birth_date_help')
        ->and($fields['hasCelebrateWorkAnniversary']['help'])
        ->toBe('crud.user_profile.field.has_celebrate_work_anniversary_help');
});

it('uses help texts without Slack when Slack is disabled', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new UserProfileType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve(['slack_enabled' => false]));

    expect($fields['birthDate']['help'])->toBe('crud.user_profile.field.birth_date_help_without_slack')
        ->and($fields['hasCelebrateWorkAnniversary']['help'])
        ->toBe('crud.user_profile.field.has_celebrate_work_anniversary_help_without_slack');
});

it('rejects a non-bool slack_enabled option', function (): void {
    $resolver = new OptionsResolver();
    (new UserProfileType())->configureOptions($resolver);

    expect(fn () => $resolver->resolve(['slack_enabled' => 'no']))
        ->toThrow(InvalidOptionsException::class);
});
