<?php

declare(strict_types=1);

namespace App\Infrastructure\Validator;

use App\Application\Regulation\Command\Location\SaveNumberedRoadCommand;
use App\Application\Regulation\Command\SaveMeasureCommand;
use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\MeasureTypeEnum;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class SaveMeasureCommandConstraintValidator extends ConstraintValidator
{
    // Sous-commande qui porte le sens, selon le type de voie de la localisation.
    // La ville entière, la zone et la route entière n'ont pas de sens : elles ne sont pas concernées.
    private const DIRECTION_FIELD_BY_ROAD_TYPE = [
        RoadTypeEnum::LANE->value => 'namedStreet',
        RoadTypeEnum::DEPARTMENTAL_ROAD->value => 'departmentalRoad',
        RoadTypeEnum::NATIONAL_ROAD->value => 'nationalRoad',
        RoadTypeEnum::RAW_GEOJSON->value => 'rawGeoJSON',
    ];

    public function validate(mixed $command, Constraint $constraint): void
    {
        if (!$command instanceof SaveMeasureCommand) {
            throw new UnexpectedValueException($command, SaveMeasureCommand::class);
        }

        if ($command->type === MeasureTypeEnum::ONE_WAY->value) {
            $this->validateOneWayDirections($command);
        }

        if ($command->regulationOrder?->isZfe()) {
            $this->validateZfe($command);
        }
    }

    /**
     * Un sens unique n'a de signification que dans un sens : « Double sens » est refusé.
     */
    private function validateOneWayDirections(SaveMeasureCommand $command): void
    {
        foreach ($command->locations as $index => $location) {
            $field = self::DIRECTION_FIELD_BY_ROAD_TYPE[$location->roadType] ?? null;

            if ($field === null || $location->$field === null) {
                continue;
            }

            // Route entière : pas d'extrémités A et B, donc pas de sens à choisir.
            if ($location->$field instanceof SaveNumberedRoadCommand && $location->$field->isEntireRoad) {
                continue;
            }

            if ($location->$field->direction === DirectionEnum::BOTH->value) {
                $this->context->buildViolation('measure.locations.error.one_way_direction')
                    ->atPath(\sprintf('locations[%s].%s.direction', $index, $field))
                    ->addViolation();
            }
        }
    }

    /**
     * Une mesure d'arrêté ZFE vise des catégories Crit'Air, éventuellement limitées à certaines
     * catégories de véhicules.
     */
    private function validateZfeVehicles(SaveMeasureCommand $command): void
    {
        $vehicleSet = $command->vehicleSet;

        // « Tous les véhicules » n'a pas de sens pour une ZFE, et une telle mesure serait
        // exportée vers les navigateurs (CIFS) comme une fermeture de toute la zone.
        if (!$vehicleSet || $vehicleSet->allVehicles === true) {
            $this->context->buildViolation('measure.vehicle_set.error.zfe_all_vehicles')
                ->atPath('vehicleSet.allVehicles')
                ->addViolation();

            return;
        }

        if (!\in_array(VehicleTypeEnum::CRITAIR->value, $vehicleSet->restrictedTypes, true)) {
            $this->context->buildViolation('measure.vehicle_set.error.zfe_critair_required')
                ->atPath('vehicleSet.restrictedTypes')
                ->addViolation();
        }

        // Les valeurs inconnues sont déjà signalées par les contraintes du champ
        $otherTypes = array_diff(VehicleTypeEnum::restrictedValues(), array_column(VehicleTypeEnum::zfeRestrictedCases(), 'value'));

        if (array_intersect($vehicleSet->restrictedTypes, $otherTypes)) {
            $this->context->buildViolation('measure.vehicle_set.error.zfe_restricted_types')
                ->atPath('vehicleSet.restrictedTypes')
                ->addViolation();
        }

        // Seules les dérogations propres aux ZFE sont admises : les autres se décrivent dans « Autres »
        $otherExemptions = array_diff(VehicleTypeEnum::exemptedValues(), array_column(VehicleTypeEnum::zfeExemptedCases(), 'value'));

        if (array_intersect($vehicleSet->exemptedTypes, $otherExemptions)) {
            $this->context->buildViolation('measure.vehicle_set.error.zfe_exempted_types')
                ->atPath('vehicleSet.exemptedTypes')
                ->addViolation();
        }
    }

    /**
     * Une mesure d'arrêté ZFE interdit la circulation ou le stationnement à certains véhicules,
     * sur une ville entière ou une zone.
     */
    private function validateZfe(SaveMeasureCommand $command): void
    {
        $type = MeasureTypeEnum::tryFrom($command->type ?? '');

        // Un type vide ou inconnu est déjà signalé par les contraintes du champ
        if ($type && !\in_array($type, MeasureTypeEnum::zfeCases(), true)) {
            $this->context->buildViolation('measure.error.zfe_type')
                ->atPath('type')
                ->addViolation();
        }

        $this->validateZfeVehicles($command);

        foreach ($command->locations as $index => $location) {
            $roadType = RoadTypeEnum::tryFrom($location->roadType ?? '');

            if ($roadType && !\in_array($roadType, RoadTypeEnum::zfeCases(), true)) {
                $this->context->buildViolation('measure.locations.error.zfe_road_type')
                    ->atPath(\sprintf('locations[%s].roadType', $index))
                    ->addViolation();
            }
        }
    }
}
