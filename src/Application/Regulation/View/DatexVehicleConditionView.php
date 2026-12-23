<?php

declare(strict_types=1);

namespace App\Application\Regulation\View;

use App\Domain\Regulation\Enum\CritairEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;

final class DatexVehicleConditionView
{
    public ?string $type = null;
    public ?string $nonVehicularRoadUser = null;
    public ?string $emissionClassificationOther = null;
    public ?string $vehicleUsage = null;
    public ?string $accessConditionType = null;
    public ?string $driverCharacteristic = null;
    public bool $isDangerousSubstances = false;
    public bool $isOther = false;
    public readonly ?string $otherTypeText;

    // Types sans équivalent DATEX II : exposés en texte libre, comme le type « Autres »
    private const OTHER_TYPE_TEXTS = [
        VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT->value => 'Transports en commun à faibles émissions',
        VehicleTypeEnum::ZFE_PASS->value => 'Pass ZFE',
    ];

    public function __construct(
        string $vehicleType,
        public readonly ?float $maxWeight = null,
        public readonly ?float $maxWidth = null,
        public readonly ?float $maxLength = null,
        public readonly ?float $maxHeight = null,
        public readonly bool $isExempted = false,
        ?string $otherTypeText = null,
    ) {
        $this->otherTypeText = $otherTypeText ?? self::OTHER_TYPE_TEXTS[$vehicleType] ?? null;

        switch ($vehicleType) {
            case VehicleTypeEnum::PEDESTRIANS->value:
                $this->nonVehicularRoadUser = $vehicleType;
                break;
            case VehicleTypeEnum::EMERGENCY_SERVICES->value:
            case VehicleTypeEnum::ROAD_MAINTENANCE_OR_CONSTRUCTION->value:
            case VehicleTypeEnum::TAXI->value:
            case VehicleTypeEnum::CAR_SHARING->value:
            case VehicleTypeEnum::CITY_LOGISTICS->value:
            case VehicleTypeEnum::MILITARY->value:
                // Ces valeurs appartiennent à VehicleUsageEnum en DATEX II, pas à VehicleTypeEnum.
                $this->vehicleUsage = $vehicleType;
                break;
            case VehicleTypeEnum::POLICE->value:
                // No dedicated DATEX II value for police: collapse to emergencyServices (police is part of emergency services).
                $this->vehicleUsage = VehicleTypeEnum::EMERGENCY_SERVICES->value;
                break;
            case VehicleTypeEnum::COMMERCIAL->value:
                // « Transports en commun » : DATEX II n'a pas de notion de transport public, et vehicleUsage=commercial
                // est lu comme « véhicule utilitaire » par les calculateurs d'itinéraires. On expose donc le type bus.
                $this->type = 'bus';
                break;
            case VehicleTypeEnum::DESSERTE_LOCALE->value:
                $this->accessConditionType = 'destinationTraffic';
                break;
            case VehicleTypeEnum::LOCAL_RESIDENT->value:
            case VehicleTypeEnum::DISABLED_WITH_PERMIT->value:
                // Ces valeurs appartiennent à DriverCharacteristicsTypeEnum en DATEX II
                $this->driverCharacteristic = $vehicleType;
                break;
            case CritairEnum::CRITAIR_0->value:
            case CritairEnum::CRITAIR_1->value:
            case CritairEnum::CRITAIR_2->value:
            case CritairEnum::CRITAIR_3->value:
            case CritairEnum::CRITAIR_4->value:
            case CritairEnum::CRITAIR_5->value:
                $this->emissionClassificationOther = $vehicleType;
                break;
            case VehicleTypeEnum::OTHER->value:
            case VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT->value:
            case VehicleTypeEnum::ZFE_PASS->value:
                $this->isOther = true;
                break;
            case VehicleTypeEnum::HAZARDOUS_MATERIALS->value:
                $this->isDangerousSubstances = true;
                break;
            default:
                $this->type = $vehicleType;
        }
    }
}
