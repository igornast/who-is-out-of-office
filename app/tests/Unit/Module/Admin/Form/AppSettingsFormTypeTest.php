<?php

declare(strict_types=1);

use App\Module\Admin\Form\AppSettingsFormType;
use App\Shared\DTO\Settings\AppSettingsDTO;
use App\Shared\Enum\SlackRequestModeEnum;
use App\Shared\Enum\WeeklyDigestDayEnum;
use App\Tests\_fixtures\Shared\DTO\Settings\AppSettingsDTOFixture;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\OptionsResolver;

it('configures data_class as AppSettingsDTO with admin translation domain', function (): void {
    $formType = new AppSettingsFormType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);

    $resolved = $resolver->resolve();

    expect($resolved['data_class'])->toBe(AppSettingsDTO::class)
        ->and($resolved['translation_domain'])->toBe('admin');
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

    $formType = new AppSettingsFormType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields)->toHaveCount(13)
        ->and($fields['autoApprove']['type'])->toBe(CheckboxType::class)
        ->and($fields['autoApproveDelay']['type'])->toBe(IntegerType::class)
        ->and($fields['defaultAnnualAllowance']['type'])->toBe(IntegerType::class)
        ->and($fields['minNoticeDays']['type'])->toBe(IntegerType::class)
        ->and($fields['maxConsecutiveDays']['type'])->toBe(IntegerType::class)
        ->and($fields['skipWeekendHolidays']['type'])->toBe(CheckboxType::class)
        ->and($fields['mcpEnabled']['type'])->toBe(CheckboxType::class)
        ->and($fields['slackStatusSyncEnabled']['type'])->toBe(CheckboxType::class)
        ->and($fields['organizationName']['type'])->toBe(TextType::class)
        ->and($fields['weeklyDigestDay']['type'])->toBe(EnumType::class)
        ->and($fields['weeklyDigestTime']['type'])->toBe(TimeType::class)
        ->and($fields['weeklyDigestTimezone']['type'])->toBe(TimezoneType::class)
        ->and($fields['slackRequestMode']['type'])->toBe(EnumType::class)
        ->and($fields['slackRequestMode']['options']['class'])->toBe(SlackRequestModeEnum::class)
        ->and($fields['slackRequestMode']['options']['choice_label'](SlackRequestModeEnum::Informational))
        ->toBe('crud.app_settings.slack_request_mode.informational');
});

it('checkbox fields are not required', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new AppSettingsFormType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['autoApprove']['required'])->toBeFalse()
        ->and($fields['skipWeekendHolidays']['required'])->toBeFalse()
        ->and($fields['mcpEnabled']['required'])->toBeFalse()
        ->and($fields['slackStatusSyncEnabled']['required'])->toBeFalse();
});

it('integer fields are required', function (): void {
    $fields = [];

    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnUsing(
        function (string $child, string $type, array $options = []) use (&$fields, $builder) {
            $fields[$child] = $options;

            return $builder;
        }
    );

    $formType = new AppSettingsFormType();
    $resolver = new OptionsResolver();
    $formType->configureOptions($resolver);
    $formType->buildForm($builder, $resolver->resolve());

    expect($fields['autoApproveDelay']['required'])->toBeTrue()
        ->and($fields['defaultAnnualAllowance']['required'])->toBeTrue()
        ->and($fields['minNoticeDays']['required'])->toBeTrue()
        ->and($fields['maxConsecutiveDays']['required'])->toBeTrue()
        ->and($fields['organizationName']['required'])->toBeTrue()
        ->and($fields['weeklyDigestDay']['required'])->toBeTrue()
        ->and($fields['weeklyDigestTime']['required'])->toBeTrue()
        ->and($fields['weeklyDigestTimezone']['required'])->toBeTrue()
        ->and($fields['slackRequestMode']['required'])->toBeTrue();
});

it('enables Slack fields by default', function (): void {
    $resolver = new OptionsResolver();
    (new AppSettingsFormType())->configureOptions($resolver);

    expect($resolver->resolve()['slack_enabled'])->toBeTrue();
});

it('rejects a non-bool slack_enabled option', function (): void {
    $resolver = new OptionsResolver();
    (new AppSettingsFormType())->configureOptions($resolver);

    expect(fn () => $resolver->resolve(['slack_enabled' => 'no']))
        ->toThrow(InvalidOptionsException::class);
});

it('removes the Slack fields when Slack is disabled', function (): void {
    $removed = [];
    $builder = mock(FormBuilderInterface::class);
    $builder->allows('add')->andReturnSelf();
    $builder->allows('remove')->andReturnUsing(function (string $field) use (&$removed, $builder): FormBuilderInterface {
        $removed[] = $field;

        return $builder;
    });

    $resolver = new OptionsResolver();
    (new AppSettingsFormType())->configureOptions($resolver);
    (new AppSettingsFormType())->buildForm($builder, $resolver->resolve(['slack_enabled' => false]));

    expect($removed)->toBe(AppSettingsFormType::SLACK_FIELDS);
});

it('keeps stored Slack settings when a Slack-disabled form is submitted', function (): void {
    $settings = new AppSettingsDTO(
        autoApprove: false,
        autoApproveDelay: 2,
        defaultAnnualAllowance: 20,
        minNoticeDays: 1,
        maxConsecutiveDays: 5,
        skipWeekendHolidays: true,
        slackStatusSyncEnabled: true,
        organizationName: 'Acme',
        weeklyDigestTime: '10:30',
        weeklyDigestTimezone: 'Europe/Warsaw',
        weeklyDigestDay: WeeklyDigestDayEnum::Wednesday,
        slackRequestMode: SlackRequestModeEnum::Informational,
    );
    $form = Forms::createFormFactory()->create(
        AppSettingsFormType::class,
        $settings,
        ['slack_enabled' => false],
    );

    $form->submit([
        'autoApprove' => false,
        'autoApproveDelay' => 3,
        'defaultAnnualAllowance' => 21,
        'minNoticeDays' => 2,
        'maxConsecutiveDays' => 6,
        'organizationName' => 'Updated Acme',
    ]);

    expect($form->has('slackStatusSyncEnabled'))->toBeFalse()
        ->and($form->has('mcpEnabled'))->toBeTrue()
        ->and($settings->skipWeekendHolidays)->toBeTrue()
        ->and($settings->slackStatusSyncEnabled)->toBeTrue()
        ->and($settings->weeklyDigestDay)->toBe(WeeklyDigestDayEnum::Wednesday)
        ->and($settings->weeklyDigestTime)->toBe('10:30')
        ->and($settings->weeklyDigestTimezone)->toBe('Europe/Warsaw')
        ->and($form->has('slackRequestMode'))->toBeFalse()
        ->and($settings->slackRequestMode)->toBe(SlackRequestModeEnum::Informational);
});

it('rejects an unknown Slack request mode', function (): void {
    $settings = AppSettingsDTOFixture::create(['slackRequestMode' => SlackRequestModeEnum::Informational]);
    $form = Forms::createFormFactory()->create(AppSettingsFormType::class, $settings);

    $form->submit([
        'autoApprove' => false,
        'autoApproveDelay' => 3,
        'defaultAnnualAllowance' => 21,
        'minNoticeDays' => 2,
        'maxConsecutiveDays' => 6,
        'skipWeekendHolidays' => false,
        'mcpEnabled' => false,
        'slackStatusSyncEnabled' => false,
        'organizationName' => 'Acme',
        'weeklyDigestDay' => 'WED',
        'weeklyDigestTime' => '10:30',
        'weeklyDigestTimezone' => 'Europe/Warsaw',
        'slackRequestMode' => 'buttons',
    ]);

    expect($form->get('slackRequestMode')->isSynchronized())->toBeFalse()
        ->and($settings->slackRequestMode)->toBe(SlackRequestModeEnum::Informational);
});
