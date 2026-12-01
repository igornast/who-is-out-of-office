<?php

declare(strict_types=1);

namespace App\Module\Admin\Form;

use App\Module\Admin\DTO\HolidayCalendarImportDTO;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class HolidayCalendarImportFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('country', ChoiceType::class, [
                'choices' => $options['country_choices'],
                'label' => 'crud.holiday_import.field.country',
                'placeholder' => '—',
            ])
            ->add('year', ChoiceType::class, [
                'choices' => $options['year_choices'],
                'choice_translation_domain' => false,
                'empty_data' => '0',
                'label' => 'crud.holiday_import.field.year',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => HolidayCalendarImportDTO::class,
            'translation_domain' => 'admin',
            'country_choices' => [],
            'year_choices' => [],
        ]);

        $resolver->setAllowedTypes('country_choices', 'array');
        $resolver->setAllowedTypes('year_choices', 'array');
    }
}
