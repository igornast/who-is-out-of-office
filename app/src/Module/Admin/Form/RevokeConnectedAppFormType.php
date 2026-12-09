<?php

declare(strict_types=1);

namespace App\Module\Admin\Form;

use App\Module\Admin\DTO\RevokeConnectedAppDTO;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class RevokeConnectedAppFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('grantId', HiddenType::class)
            ->add('submit', SubmitType::class, [
                'label' => 'settings.connected_apps.action.revoke',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RevokeConnectedAppDTO::class,
            'csrf_token_id' => 'oauth_grant_revoke',
            'translation_domain' => 'admin',
        ]);
    }
}
