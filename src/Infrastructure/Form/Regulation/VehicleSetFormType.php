<?php

declare(strict_types=1);

namespace App\Infrastructure\Form\Regulation;

use App\Application\Regulation\Command\VehicleSet\SaveVehicleSetCommand;
use App\Domain\Regulation\Enum\CritairEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class VehicleSetFormType extends AbstractType
{
    private const ZFE_HEAVY_GOODS_VEHICLE_MIN_WEIGHT = 3.5;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(
                'allVehicles',
                ChoiceType::class,
                options: [
                    'choices' => [
                        'regulation.vehicle_set.all_vehicles.yes' => 'yes',
                        'regulation.vehicle_set.all_vehicles.no' => 'no',
                    ],
                    'label' => 'regulation.vehicle_set.all_vehicles',
                    'help' => 'regulation.vehicle_set.all_vehicles.help',
                    'expanded' => true,
                    'multiple' => false,
                ],
            )
            ->add(
                'restrictedTypes',
                ChoiceType::class,
                options: $this->getRestrictedTypesOptions($options['isZfe']),
            )
            ->add(
                'heavyweightMaxWeight',
                ChoiceType::class,
                options : [
                    'choices' => [
                        '3.5' => 3.5,
                        '7.5' => 7.5,
                        '12' => 12,
                        '15' => 15,
                        '19' => 19,
                        '26' => 26,
                        '32' => 32,
                        '44' => 44,
                    ],
                    'label' => 'regulation.vehicle_set.heavyweightMaxWeight',
                    'placeholder' => 'regulation.vehicle_set.heavyweightMaxWeight.placeholder',
                    'help' => 'regulation.vehicle_set.heavyweightMaxWeight.help',
                    'required' => false,
                ],
            )
            ->add(
                'maxWidth',
                NumberType::class,
                options: [
                    'label' => 'regulation.vehicle_set.maxWidth',
                    'required' => false,
                ],
            )
            ->add(
                'maxLength',
                NumberType::class,
                options: [
                    'label' => 'regulation.vehicle_set.maxLength',
                    'required' => false,
                ],
            )
            ->add(
                'maxHeight',
                NumberType::class,
                options: [
                    'label' => 'regulation.vehicle_set.maxHeight',
                    'required' => false,
                ],
            )
            ->add(
                'critairTypes',
                ChoiceType::class,
                options: $this->getCritairTypesOptions(),
            )
            ->add(
                'otherRestrictedTypeText',
                TextareaType::class,
                options: [
                    'label' => 'regulation.vehicle_set.other_restricted_type_text',
                    'help' => 'regulation.vehicle_set.other_restricted_type_text.help',
                ],
            )
            ->add(
                'exemptedTypes',
                ChoiceType::class,
                options: $this->getExemptedTypesOptions($options['isZfe']),
            )
            ->add(
                'otherExemptedTypeText',
                TextareaType::class,
                options: [
                    'label' => 'regulation.vehicle_set.other_exempted_type_text',
                    'help' => 'regulation.vehicle_set.other_exempted_type_text.help',
                ],
            )
        ;

        if ($options['isZfe']) {
            // Nouvelle mesure (aucune dérogation enregistrée) : les dérogations nationales aux ZFE sont
            // pré-cochées. Une mesure existante garde ses dérogations, même si elle n'en a aucune.
            $builder->get('exemptedTypes')
                ->addModelTransformer(
                    new CallbackTransformer(
                        transform: fn ($exemptedTypes) => $exemptedTypes ?? array_column(VehicleTypeEnum::zfeNationalExemptedCases(), 'value'),
                        reverseTransform: fn ($value) => $value,
                    ),
                );

            // Le formulaire ZFE ne demande pas de poids : un poids-lourd y est un véhicule de plus de 3,5 tonnes
            $builder->addEventListener(FormEvents::SUBMIT, function (FormEvent $event): void {
                $command = $event->getData();

                if (
                    \in_array(VehicleTypeEnum::HEAVY_GOODS_VEHICLE->value, $command->restrictedTypes ?? [], true)
                    && !$command->heavyweightMaxWeight
                ) {
                    $command->heavyweightMaxWeight = self::ZFE_HEAVY_GOODS_VEHICLE_MIN_WEIGHT;
                }
            });
        } else {
            // Les catégories Crit'Air, les catégories de véhicules et les dérogations ZFE sont réservées
            // aux arrêtés ZFE. Une mesure d'un autre arrêté qui en porte déjà (saisie antérieure, arrêté
            // qui n'est plus une ZFE) les conserve pour rester modifiable.
            $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
                $command = $event->getData();
                $existingZfeTypes = array_intersect(
                    $command->restrictedTypes ?? [],
                    array_column(VehicleTypeEnum::zfeOnlyRestrictedCases(), 'value'),
                );

                if ($existingZfeTypes) {
                    $event->getForm()->add(
                        'restrictedTypes',
                        ChoiceType::class,
                        options: $this->getRestrictedTypesOptions(isZfe: false, existingZfeTypes: $existingZfeTypes),
                    );
                }

                $existingZfeExemptions = array_intersect(
                    $command->exemptedTypes ?? [],
                    array_column(VehicleTypeEnum::zfeOnlyExemptedCases(), 'value'),
                );

                if ($existingZfeExemptions) {
                    $event->getForm()->add(
                        'exemptedTypes',
                        ChoiceType::class,
                        options: $this->getExemptedTypesOptions(isZfe: false, existingZfeTypes: $existingZfeExemptions),
                    );
                }
            });
        }

        $builder->get('critairTypes')
            ->addModelTransformer(
                new CallbackTransformer(
                    transform: fn ($critairTypes) => $critairTypes ?? [CritairEnum::CRITAIR_4->value, CritairEnum::CRITAIR_5->value],
                    reverseTransform: fn ($value) => $value,
                ),
            );

        $builder->get('allVehicles')
            ->addModelTransformer(
                new CallbackTransformer(
                    transform: function (?bool $property): string {
                        return $property === null ? '' : ($property ? 'yes' : 'no');
                    },
                    reverseTransform: function (?string $property): ?bool {
                        return $property === null ? null : ($property === 'yes' ? true : false);
                    },
                ),
            );
    }

    /**
     * @param string[] $existingZfeTypes types réservés aux ZFE déjà portés par la mesure d'un autre arrêté
     */
    private function getRestrictedTypesOptions(bool $isZfe, array $existingZfeTypes = []): array
    {
        $choices = [];

        foreach ($isZfe ? VehicleTypeEnum::zfeRestrictedCases() : VehicleTypeEnum::restrictedCases() as $case) {
            if (
                !$isZfe
                && \in_array($case, VehicleTypeEnum::zfeOnlyRestrictedCases(), true)
                && !\in_array($case->value, $existingZfeTypes, true)
            ) {
                continue;
            }

            // En ZFE le poids-lourd est une catégorie de véhicules, pas un seuil de poids à préciser
            $label = $isZfe && $case === VehicleTypeEnum::HEAVY_GOODS_VEHICLE
                ? 'regulation.vehicle_set.type.heavyGoodsVehicle.zfe'
                : \sprintf('regulation.vehicle_set.type.%s', $case->value);

            $choices[$label] = $case->value;
        }

        return [
            'choices' => $choices,
            'label' => $isZfe ? 'regulation.vehicle_set.zfe_categories' : 'regulation.vehicle_set.restricted_types',
            'help' => $isZfe ? 'regulation.vehicle_set.zfe_categories.help' : 'regulation.vehicle_set.restricted_types.help',
            // En ZFE les catégories de véhicules précisent les catégories Crit'Air : aucune n'est obligatoire
            'required' => !$isZfe,
            'expanded' => true,
            'multiple' => true,
        ];
    }

    private function getCritairTypesOptions(): array
    {
        $choices = [];

        foreach (CritairEnum::critairCases() as $value => $case) {
            $choices[$value] = $case->value;
        }

        return [
            'choices' => $choices,
            'label' => 'regulation.vehicle_set.critair',
            'help' => 'regulation.vehicle_set.critair.help',
            'expanded' => true,
            'multiple' => true,
            'required' => false,
        ];
    }

    /**
     * @param string[] $existingZfeTypes dérogations réservées aux ZFE déjà portées par la mesure d'un autre arrêté
     */
    private function getExemptedTypesOptions(bool $isZfe, array $existingZfeTypes = []): array
    {
        $choices = [];

        foreach ($isZfe ? VehicleTypeEnum::zfeExemptedCases() : VehicleTypeEnum::exemptedCases() as $case) {
            if (
                !$isZfe
                && \in_array($case, VehicleTypeEnum::zfeOnlyExemptedCases(), true)
                && !\in_array($case->value, $existingZfeTypes, true)
            ) {
                continue;
            }

            $label = \sprintf('regulation.vehicle_set.type.%s', $case->value);

            // En ZFE, certaines dérogations portent le nom que leur donne la réglementation des ZFE
            if ($isZfe && \in_array($case, [VehicleTypeEnum::EMERGENCY_SERVICES, VehicleTypeEnum::DISABLED_WITH_PERMIT], true)) {
                $label .= '.zfe';
            }

            $choices[$label] = $case->value;
        }

        return [
            'choices' => $choices,
            'label' => 'regulation.vehicle_set.exempted_types',
            'expanded' => true,
            'multiple' => true,
        ];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SaveVehicleSetCommand::class,
            'isZfe' => false,
        ]);
        $resolver->setAllowedTypes('isZfe', 'boolean');
    }
}
