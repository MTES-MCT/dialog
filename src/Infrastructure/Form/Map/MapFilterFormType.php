<?php

declare(strict_types=1);

namespace App\Infrastructure\Form\Map;

use App\Domain\Regulation\Enum\MeasureTypeEnum;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

final class MapFilterFormType extends AbstractType
{
    public function __construct(
        private string $clientTimezone,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add(
                'measureTypes',
                ChoiceType::class,
                options: $this->getMeasureTypesOptions(),
            )
            ->add(
                'displayPermanentRegulations',
                CheckboxType::class,
                options: [
                    'label' => 'map.filter.permanents',
                    'value' => 'yes',
                    'required' => false,
                ],
            )
            ->add(
                'displayTemporaryRegulations',
                CheckboxType::class,
                options: [
                    'label' => 'map.filter.temporaries',
                    'value' => 'yes',
                    'required' => false,
                ],
            )
            ->add(
                'displayPublished',
                CheckboxType::class,
                options: [
                    'label' => 'map.filter.published',
                    'value' => 'yes',
                    'required' => false,
                ],
            )
            ->add(
                'displayDrafts',
                CheckboxType::class,
                options: [
                    'label' => 'map.filter.drafts',
                    'value' => 'yes',
                    'required' => false,
                ],
            )
            ->add(
                'statusFilterActive',
                HiddenType::class,
                options: [
                    'mapped' => false,
                    'data' => '1',
                ],
            )
            ->add(
                'displayZfe',
                CheckboxType::class,
                options: [
                    'label' => 'map.filter.zfe',
                    'value' => 'yes',
                    'required' => false,
                ],
            )
            // Marqueur de présence du filtre « Zones » : une case décochée est absente de l'URL, il
            // permet de la distinguer d'un lien créé avant l'existence du filtre (voir MapController).
            ->add(
                'zonesFilterActive',
                HiddenType::class,
                options: [
                    'mapped' => false,
                    'data' => '1',
                ],
            )
            ->add(
                'displayHeavyGoodsVehicles',
                CheckboxType::class,
                options: [
                    'label' => 'map.filter.heavy_goods_vehicles',
                    'value' => 'yes',
                    'required' => false,
                ],
            )
            ->add(
                'startDate',
                DateType::class,
                options: [
                    'label' => 'map.filter.start_date',
                    'help' => 'map.filter.start_date.help',
                    'widget' => 'single_text',
                    'view_timezone' => $this->clientTimezone,
                    'required' => false,
                ],
            )
            ->add(
                'endDate',
                DateType::class,
                options: [
                    'label' => 'map.filter.end_date',
                    'help' => 'map.filter.end_date.help',
                    'widget' => 'single_text',
                    'view_timezone' => $this->clientTimezone,
                    'required' => false,
                ],
            )
            ->add('save', SubmitType::class)
        ;
    }

    private function getMeasureTypesOptions(): array
    {
        $displayOrder = [
            MeasureTypeEnum::NO_ENTRY,
            MeasureTypeEnum::SPEED_LIMITATION,
            MeasureTypeEnum::ALTERNATE_ROAD,
            MeasureTypeEnum::PARKING_PROHIBITED,
            MeasureTypeEnum::NO_OVERTAKING,
            MeasureTypeEnum::ONE_WAY,
        ];

        $choices = [];
        foreach ($displayOrder as $case) {
            $choices[\sprintf('map.filter.type.%s', $case->value)] = $case->value;
        }

        return [
            'choices' => $choices,
            'label' => 'map.filters.title.type.restriction',
            'multiple' => true,
            'expanded' => true,
            'required' => false,
        ];
    }
}
