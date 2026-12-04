<?php

declare(strict_types=1);

namespace App\Domain\Regulation\Enum;

enum RoadTypeEnum: string
{
    case LANE = 'lane';
    case DEPARTMENTAL_ROAD = 'departmentalRoad';
    case NATIONAL_ROAD = 'nationalRoad';
    case RAW_GEOJSON = 'rawGeoJSON';
    case WHOLE_CITY = 'wholeCity';
    case ZONE = 'zone';

    /**
     * Types de localisation autorisés dans un arrêté de zone à faibles émissions (ZFE) :
     * une ZFE couvre un périmètre, pas une voie.
     *
     * @return self[]
     */
    public static function zfeCases(): array
    {
        return [self::WHOLE_CITY, self::ZONE];
    }
}
