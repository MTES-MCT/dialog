<?php

declare(strict_types=1);

namespace App\Domain\Regulation\Enum;

enum VehicleTypeEnum: string
{
    // NOTE: this enum combines items from multiple DATEX II enums, including VehicleTypeEnum, VehicleUsageEnum, and NonVehicularRoadUserTypeEnum.
    // So it is not a 1:1 mapping with DATEX II's VehicleTypeEnum, although it shares the same name.
    case HEAVY_GOODS_VEHICLE = 'heavyGoodsVehicle'; // Vehicles with a total weight above 3,500 kg (vehicle and load)
    case DIMENSIONS = 'dimensions'; // CUSTOM: Vehicle characterized by its maximum dimensions
    case COMMERCIAL = 'commercial'; // Libellé « Transports en commun » : exposé en DATEX II avec vehicleType=bus.
    case PEDESTRIANS = 'pedestrians'; // Pedestrians.
    case BICYCLE = 'bicycle'; // Bicycle.
    case EMERGENCY_SERVICES = 'emergencyServices'; // A motor vehicle of category M intended for the transport of sick or injured people and having special equipment for such purpose.
    case CRITAIR = 'critair';
    case OTHER = 'other';
    case TAXI = 'taxi';
    case CAR_SHARING = 'carSharing';
    case CITY_LOGISTICS = 'cityLogistics';
    case HAZARDOUS_MATERIALS = 'hazardousMaterials';
    case ROAD_MAINTENANCE_OR_CONSTRUCTION = 'roadMaintenanceOrConstruction';
    // CUSTOM UI label "Véhicules de police". DATEX II has no dedicated police value: maps to vehicleUsage=emergencyServices.
    case POLICE = 'police';
    // CUSTOM: mapped to DATEX II AccessCondition with accessConditionType=destinationTraffic
    case DESSERTE_LOCALE = 'desserteLocale';
    // Mapped to DATEX II DriverCondition with driverCharacteristicsType=localResident
    case LOCAL_RESIDENT = 'localResident';
    // Catégories de véhicules des arrêtés ZFE. Les valeurs sont celles du VehicleTypeEnum de DATEX II.
    case PASSENGER_CAR = 'passengerCar'; // Véhicules particuliers
    case LIGHT_COMMERCIAL_VEHICLE = 'lightCommercialVehicle'; // Véhicules utilitaires légers
    case BUS = 'bus'; // Autobus et autocars
    case MOTORCYCLE = 'motorcycle'; // 2, 3 et 4 roues à moteur
    // Dérogations propres aux arrêtés ZFE
    case MILITARY = 'military'; // Véhicules du ministère de la Défense. DATEX II : vehicleUsage=military
    case LOW_EMISSION_PUBLIC_TRANSPORT = 'lowEmissionPublicTransport'; // Transports en commun à faibles émissions. Sans équivalent DATEX II
    // Titulaires de la carte mobilité inclusion « stationnement ». DATEX II : DriverCondition avec driverCharacteristicsType=disabledWithPermit
    case DISABLED_WITH_PERMIT = 'disabledWithPermit';
    case ZFE_PASS = 'zfePass'; // Pass ZFE (dérogation locale). Sans équivalent DATEX II

    /**
     * Tous les types de véhicules qu'une restriction peut viser.
     */
    public static function restrictedCases(): array
    {
        return [
            VehicleTypeEnum::HEAVY_GOODS_VEHICLE,
            VehicleTypeEnum::DIMENSIONS,
            VehicleTypeEnum::CRITAIR,
            VehicleTypeEnum::HAZARDOUS_MATERIALS,
            VehicleTypeEnum::PASSENGER_CAR,
            VehicleTypeEnum::LIGHT_COMMERCIAL_VEHICLE,
            VehicleTypeEnum::BUS,
            VehicleTypeEnum::MOTORCYCLE,
            VehicleTypeEnum::OTHER,
        ];
    }

    /**
     * Types proposés dans un arrêté de zone à faibles émissions (ZFE) : les catégories Crit'Air,
     * puis les catégories de véhicules dans l'ordre d'affichage.
     */
    public static function zfeRestrictedCases(): array
    {
        return [
            VehicleTypeEnum::CRITAIR,
            VehicleTypeEnum::PASSENGER_CAR,
            VehicleTypeEnum::LIGHT_COMMERCIAL_VEHICLE,
            VehicleTypeEnum::HEAVY_GOODS_VEHICLE,
            VehicleTypeEnum::BUS,
            VehicleTypeEnum::MOTORCYCLE,
            VehicleTypeEnum::OTHER,
        ];
    }

    /**
     * Types réservés aux arrêtés ZFE : ils ne sont pas proposés dans le formulaire des autres arrêtés.
     */
    public static function zfeOnlyRestrictedCases(): array
    {
        return [
            VehicleTypeEnum::CRITAIR,
            VehicleTypeEnum::PASSENGER_CAR,
            VehicleTypeEnum::LIGHT_COMMERCIAL_VEHICLE,
            VehicleTypeEnum::BUS,
            VehicleTypeEnum::MOTORCYCLE,
        ];
    }

    /**
     * Toutes les dérogations qu'une restriction peut accorder.
     */
    public static function exemptedCases(): array
    {
        return [
            VehicleTypeEnum::COMMERCIAL,
            VehicleTypeEnum::EMERGENCY_SERVICES,
            VehicleTypeEnum::BICYCLE,
            VehicleTypeEnum::PEDESTRIANS,
            VehicleTypeEnum::TAXI,
            VehicleTypeEnum::CAR_SHARING,
            VehicleTypeEnum::ROAD_MAINTENANCE_OR_CONSTRUCTION,
            VehicleTypeEnum::CITY_LOGISTICS,
            VehicleTypeEnum::POLICE,
            VehicleTypeEnum::DESSERTE_LOCALE,
            VehicleTypeEnum::LOCAL_RESIDENT,
            VehicleTypeEnum::MILITARY,
            VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT,
            VehicleTypeEnum::DISABLED_WITH_PERMIT,
            VehicleTypeEnum::ZFE_PASS,
            VehicleTypeEnum::OTHER,
        ];
    }

    /**
     * Dérogations proposées dans un arrêté de zone à faibles émissions (ZFE), dans l'ordre d'affichage.
     */
    public static function zfeExemptedCases(): array
    {
        return [
            VehicleTypeEnum::MILITARY,
            VehicleTypeEnum::EMERGENCY_SERVICES,
            VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT,
            VehicleTypeEnum::DISABLED_WITH_PERMIT,
            VehicleTypeEnum::ZFE_PASS,
            VehicleTypeEnum::OTHER,
        ];
    }

    /**
     * Dérogations réservées aux arrêtés ZFE : elles ne sont pas proposées dans le formulaire des autres arrêtés.
     */
    public static function zfeOnlyExemptedCases(): array
    {
        return [
            VehicleTypeEnum::MILITARY,
            VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT,
            VehicleTypeEnum::DISABLED_WITH_PERMIT,
            VehicleTypeEnum::ZFE_PASS,
        ];
    }

    /**
     * Dérogations nationales aux ZFE : pré-cochées dans une nouvelle mesure d'arrêté ZFE.
     *
     * @see https://www.mieuxrespirerenville.gouv.fr/fiches-thematique/derogations/derogations-nationales
     */
    public static function zfeNationalExemptedCases(): array
    {
        return [
            VehicleTypeEnum::MILITARY,
            VehicleTypeEnum::EMERGENCY_SERVICES,
            VehicleTypeEnum::LOW_EMISSION_PUBLIC_TRANSPORT,
            VehicleTypeEnum::DISABLED_WITH_PERMIT,
        ];
    }

    public static function restrictedValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::restrictedCases());
    }

    public static function exemptedValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::exemptedCases());
    }
}
