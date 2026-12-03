<?php

declare(strict_types=1);

namespace App\Infrastructure\Form\Regulation;

use App\Application\Regulation\Command\SaveRegulationGeneralInfoCommand;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Lien vers le site de la collectivité d'un arrêté ZFE.
 *
 * Le lien fait partie des informations générales de l'arrêté : ce formulaire n'en édite que ce champ.
 */
final class WebsiteUrlFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(
                'websiteUrl',
                UrlType::class,
                options: [
                    'label' => 'regulation.website_url.form.url',
                    'help' => 'regulation.website_url.form.url.help',
                    'required' => false,
                    'default_protocol' => 'https',
                ],
            )
            ->add(
                'save',
                SubmitType::class,
                options: [
                    'label' => 'common.form.validate',
                ],
            )
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SaveRegulationGeneralInfoCommand::class,
        ]);
    }
}
