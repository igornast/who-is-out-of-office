<?php

declare(strict_types=1);

namespace App\Module\OAuth\Form;

use App\Module\OAuth\DTO\OAuthConsentDTO;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class OAuthConsentFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('requestId', HiddenType::class)
            ->add('decision', ChoiceType::class, [
                'choices' => [
                    OAuthConsentDTO::DECISION_APPROVE,
                    OAuthConsentDTO::DECISION_DENY,
                ],
                'expanded' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OAuthConsentDTO::class,
            'csrf_token_id' => 'oauth_consent',
            'translation_domain' => 'oauth',
        ]);
    }
}
