<?php

declare(strict_types=1);

namespace App\Infrastructure\Form\Regulation;

use App\Application\Regulation\Command\Location\SaveLocationCommand;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\Specification\CanUseRawGeoJSON;
use App\Domain\User\Organization;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class LocationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(
                'roadType',
                ChoiceType::class,
                options: $this->getRoadTypeOptions(isZfe: $options['isZfe']),
            )
            ->add(RoadTypeEnum::DEPARTMENTAL_ROAD->value, NumberedRoadFormType::class, [
                'roadType' => RoadTypeEnum::DEPARTMENTAL_ROAD->value,
                'administrators' => $options['administrators'][RoadTypeEnum::DEPARTMENTAL_ROAD->value],
                'label' => false,
            ])
            ->add(RoadTypeEnum::NATIONAL_ROAD->value, NumberedRoadFormType::class, [
                'roadType' => RoadTypeEnum::NATIONAL_ROAD->value,
                'administrators' => $options['administrators'][RoadTypeEnum::NATIONAL_ROAD->value],
                'storage_areas' => $options['storage_areas'],
                'label' => false,
            ])
            ->add('namedStreet', NamedStreetFormType::class, [
                'label' => false,
            ])
            ->add('rawGeoJSON', RawGeoJSONFormType::class, [
                'label' => false,
                'with_exceptions' => true,
                'with_direction' => true,
                'administrators' => $options['administrators'],
            ])
            ->add('wholeCity', WholeCityFormType::class, [
                'label' => false,
                'organization' => $options['organization'],
                'administrators' => $options['administrators'],
            ])
            ->add('zone', ZoneFormType::class, [
                'label' => false,
                'with_exceptions' => true,
                'administrators' => $options['administrators'],
            ])
        ;

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($options) {
            $form = $event->getForm();
            $command = $event->getData();

            $isRawGeoJSON = $command?->roadType === RoadTypeEnum::RAW_GEOJSON->value;
            $canUseRawGeoJSON = \in_array(CanUseRawGeoJSON::PERMISSION_NAME, $options['permissions']);

            if ($isRawGeoJSON || $canUseRawGeoJSON) {
                // Replace field with new options
                $form->add(
                    'roadType',
                    ChoiceType::class,
                    options: $this->getRoadTypeOptions(
                        includeRawGeoJSONOption: true,
                        isZfe: $options['isZfe'],
                    ),
                );
            }
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($options): void {
            $command = $event->getData();

            if ($command && !$command->location) {
                // Added via form collection: need to set organization
                $command->organization = $options['organization'];
            }
        });
    }

    private function getRoadTypeOptions(bool $includeRawGeoJSONOption = false, bool $isZfe = false): array
    {
        $choices = [];
        $choiceAttr = [];

        // Une ZFE couvre un périmètre : seules la ville entière et la zone sont proposées
        $cases = $isZfe ? RoadTypeEnum::zfeCases() : RoadTypeEnum::cases();

        foreach ($cases as $case) {
            $label = \sprintf('regulation.location.road.type.%s', $case->value);

            if ($case->value === RoadTypeEnum::RAW_GEOJSON->value && !$includeRawGeoJSONOption) {
                $choiceAttr[$label] = [
                    'hidden' => '',
                    'disabled' => 'disabled', // For Safari (it does not support <option hidden>)
                ];
            }

            $choices[$label] = $case->value;
        }

        return [
            'choices' => array_merge(
                ['regulation.location.type.placeholder' => ''],
                $choices,
            ),
            'choice_attr' => $choiceAttr,
            'label' => 'regulation.location.type',
            'label_attr' => [
                'class' => 'required',
            ],
        ];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'administrators' => [
                RoadTypeEnum::DEPARTMENTAL_ROAD->value => [],
                RoadTypeEnum::NATIONAL_ROAD->value => [],
            ],
            'storage_areas' => [],
            'permissions' => [],
            'organization' => null,
            'isZfe' => false,
            'data_class' => SaveLocationCommand::class,
        ]);
        $resolver->setAllowedTypes('isZfe', 'boolean');
        $resolver->setAllowedTypes('administrators', 'array');
        $resolver->setAllowedTypes('storage_areas', 'array');
        $resolver->setAllowedTypes('permissions', 'array');
        $resolver->setAllowedTypes('organization', ['null', Organization::class]);
    }
}
