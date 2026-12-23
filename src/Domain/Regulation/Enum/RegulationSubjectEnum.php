<?php

declare(strict_types=1);

namespace App\Domain\Regulation\Enum;

enum RegulationSubjectEnum: string
{
    case ROAD_MAINTENANCE = 'roadMaintenance';
    case INCIDENT = 'incident';
    case EVENT = 'event';
    case WINTER_MAINTENANCE = 'winterMaintenance';
    // Zone à faibles émissions : parcours de saisie restreint (types de restriction, localisations, véhicules)
    case ZFE = 'zfe';
    case PERMANENT_REGULATION = 'permanentRegulation';
    case OTHER = 'other';

    /**
     * Nature de l'arrêté déduite de son objet, ou null quand l'objet laisse le choix.
     * Sert à pré-remplir la nature dans le formulaire de saisie.
     */
    public function getImpliedCategory(): ?RegulationOrderCategoryEnum
    {
        return match ($this) {
            self::ROAD_MAINTENANCE,
            self::INCIDENT,
            self::EVENT,
            self::WINTER_MAINTENANCE,
            self::ZFE => RegulationOrderCategoryEnum::TEMPORARY_REGULATION,
            self::PERMANENT_REGULATION => RegulationOrderCategoryEnum::PERMANENT_REGULATION,
            self::OTHER => null,
        };
    }
}
