<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Validator;

use App\Application\Regulation\Command\Location\SaveLocationCommand;
use App\Application\Regulation\Command\Location\SaveNamedStreetCommand;
use App\Application\Regulation\Command\Location\SaveNumberedRoadCommand;
use App\Application\Regulation\Command\Location\SaveRawGeoJSONCommand;
use App\Application\Regulation\Command\Location\SaveWholeCityCommand;
use App\Application\Regulation\Command\SaveMeasureCommand;
use App\Application\Regulation\Command\VehicleSet\SaveVehicleSetCommand;
use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\MeasureTypeEnum;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use App\Domain\Regulation\RegulationOrder;
use App\Infrastructure\Validator\SaveMeasureCommandConstraint;
use App\Infrastructure\Validator\SaveMeasureCommandConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class SaveMeasureCommandConstraintValidatorTest extends ConstraintValidatorTestCase
{
    private const MESSAGE = 'measure.locations.error.one_way_direction';

    protected function createValidator(): SaveMeasureCommandConstraintValidator
    {
        return new SaveMeasureCommandConstraintValidator();
    }

    private function location(string $roadType, string $field, object $roadCommand): SaveLocationCommand
    {
        $location = new SaveLocationCommand();
        $location->roadType = $roadType;
        $location->$field = $roadCommand;

        return $location;
    }

    private function namedStreet(string $direction): SaveLocationCommand
    {
        $namedStreet = new SaveNamedStreetCommand();
        $namedStreet->direction = $direction;

        return $this->location(RoadTypeEnum::LANE->value, 'namedStreet', $namedStreet);
    }

    private function numberedRoad(string $roadType, string $direction): SaveLocationCommand
    {
        $numberedRoad = new SaveNumberedRoadCommand();
        $numberedRoad->direction = $direction;

        return $this->location($roadType, $roadType, $numberedRoad);
    }

    private function rawGeoJSON(string $direction): SaveLocationCommand
    {
        $rawGeoJSON = new SaveRawGeoJSONCommand();
        $rawGeoJSON->direction = $direction;

        return $this->location(RoadTypeEnum::RAW_GEOJSON->value, 'rawGeoJSON', $rawGeoJSON);
    }

    private function measure(string $type, SaveLocationCommand ...$locations): SaveMeasureCommand
    {
        $command = new SaveMeasureCommand();
        $command->type = $type;
        $command->locations = $locations;

        return $command;
    }

    public function testOneWayWithADirectionIsValid(): void
    {
        $this->validator->validate(
            $this->measure(
                MeasureTypeEnum::ONE_WAY->value,
                $this->namedStreet(DirectionEnum::A_TO_B->value),
                $this->numberedRoad(RoadTypeEnum::DEPARTMENTAL_ROAD->value, DirectionEnum::B_TO_A->value),
                $this->rawGeoJSON(DirectionEnum::A_TO_B->value),
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->assertNoViolation();
    }

    public function testOneWayRefusesBothDirectionsOnEveryKindOfRoad(): void
    {
        $this->validator->validate(
            $this->measure(
                MeasureTypeEnum::ONE_WAY->value,
                $this->namedStreet(DirectionEnum::BOTH->value),
                $this->namedStreet(DirectionEnum::A_TO_B->value),
                $this->numberedRoad(RoadTypeEnum::DEPARTMENTAL_ROAD->value, DirectionEnum::BOTH->value),
                $this->numberedRoad(RoadTypeEnum::NATIONAL_ROAD->value, DirectionEnum::BOTH->value),
                $this->rawGeoJSON(DirectionEnum::BOTH->value),
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->buildViolation(self::MESSAGE)->atPath('property.path.locations[0].namedStreet.direction')
            ->buildNextViolation(self::MESSAGE)->atPath('property.path.locations[2].departmentalRoad.direction')
            ->buildNextViolation(self::MESSAGE)->atPath('property.path.locations[3].nationalRoad.direction')
            ->buildNextViolation(self::MESSAGE)->atPath('property.path.locations[4].rawGeoJSON.direction')
            ->assertRaised();
    }

    public function testOneWayIgnoresEntireRoads(): void
    {
        // Route entière : pas d'extrémités A et B, donc pas de sens à choisir
        $entireRoad = $this->numberedRoad(RoadTypeEnum::NATIONAL_ROAD->value, DirectionEnum::BOTH->value);
        $entireRoad->nationalRoad->isEntireRoad = true;

        $this->validator->validate(
            $this->measure(MeasureTypeEnum::ONE_WAY->value, $entireRoad),
            new SaveMeasureCommandConstraint(),
        );

        $this->assertNoViolation();
    }

    public function testOtherMeasureTypesAcceptBothDirections(): void
    {
        foreach (MeasureTypeEnum::cases() as $type) {
            if ($type === MeasureTypeEnum::ONE_WAY) {
                continue;
            }

            $this->validator->validate(
                $this->measure($type->value, $this->namedStreet(DirectionEnum::BOTH->value)),
                new SaveMeasureCommandConstraint(),
            );
        }

        $this->assertNoViolation();
    }

    public function testLocationsWithoutDirectionAreIgnored(): void
    {
        // Ville entière : pas de sens. Localisation incomplète : les autres contraintes s'en chargent.
        $incomplete = new SaveLocationCommand();
        $incomplete->roadType = RoadTypeEnum::LANE->value;

        $this->validator->validate(
            $this->measure(
                MeasureTypeEnum::ONE_WAY->value,
                $this->location(RoadTypeEnum::WHOLE_CITY->value, 'wholeCity', new SaveWholeCityCommand()),
                $incomplete,
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->assertNoViolation();
    }

    private function zfeMeasure(string $type, ?SaveVehicleSetCommand $vehicleSet, string ...$roadTypes): SaveMeasureCommand
    {
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder->method('isZfe')->willReturn(true);

        $command = new SaveMeasureCommand($regulationOrder);
        $command->type = $type;
        $command->vehicleSet = $vehicleSet;

        foreach ($roadTypes as $roadType) {
            $location = new SaveLocationCommand();
            $location->roadType = $roadType;
            $command->locations[] = $location;
        }

        return $command;
    }

    private function vehicleSet(?bool $allVehicles, array $restrictedTypes = []): SaveVehicleSetCommand
    {
        $vehicleSet = new SaveVehicleSetCommand();
        $vehicleSet->allVehicles = $allVehicles;
        $vehicleSet->restrictedTypes = $restrictedTypes;

        return $vehicleSet;
    }

    public function testZfeMeasureIsValid(): void
    {
        foreach (MeasureTypeEnum::zfeCases() as $type) {
            $this->validator->validate(
                $this->zfeMeasure(
                    $type->value,
                    $this->vehicleSet(false, [VehicleTypeEnum::CRITAIR->value]),
                    RoadTypeEnum::WHOLE_CITY->value,
                    RoadTypeEnum::ZONE->value,
                ),
                new SaveMeasureCommandConstraint(),
            );
        }

        // L'API peut omettre allVehicles : des types restreints suffisent
        $this->validator->validate(
            $this->zfeMeasure(
                MeasureTypeEnum::NO_ENTRY->value,
                $this->vehicleSet(null, [VehicleTypeEnum::CRITAIR->value]),
                RoadTypeEnum::ZONE->value,
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->assertNoViolation();
    }

    public function testZfeRefusesOtherTypesAllVehiclesAndRoads(): void
    {
        $this->validator->validate(
            $this->zfeMeasure(
                MeasureTypeEnum::SPEED_LIMITATION->value,
                $this->vehicleSet(true),
                RoadTypeEnum::LANE->value,
                RoadTypeEnum::WHOLE_CITY->value,
                RoadTypeEnum::DEPARTMENTAL_ROAD->value,
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->buildViolation('measure.error.zfe_type')->atPath('property.path.type')
            ->buildNextViolation('measure.vehicle_set.error.zfe_all_vehicles')->atPath('property.path.vehicleSet.allVehicles')
            ->buildNextViolation('measure.locations.error.zfe_road_type')->atPath('property.path.locations[0].roadType')
            ->buildNextViolation('measure.locations.error.zfe_road_type')->atPath('property.path.locations[2].roadType')
            ->assertRaised();
    }

    public function testZfeRefusesAllVehicles(): void
    {
        // Sans véhicules précisés ou avec « tous les véhicules », la mesure viserait tout le monde
        foreach ([null, $this->vehicleSet(true, [VehicleTypeEnum::CRITAIR->value])] as $vehicleSet) {
            $this->validator->validate(
                $this->zfeMeasure(MeasureTypeEnum::NO_ENTRY->value, $vehicleSet, RoadTypeEnum::ZONE->value),
                new SaveMeasureCommandConstraint(),
            );
        }

        $this->buildViolation('measure.vehicle_set.error.zfe_all_vehicles')->atPath('property.path.vehicleSet.allVehicles')
            ->buildNextViolation('measure.vehicle_set.error.zfe_all_vehicles')->atPath('property.path.vehicleSet.allVehicles')
            ->assertRaised();
    }

    public function testZfeRequiresCritairAndRefusesOtherRestrictedTypes(): void
    {
        // Catégories de véhicules sans catégories Crit'Air
        $this->validator->validate(
            $this->zfeMeasure(
                MeasureTypeEnum::NO_ENTRY->value,
                $this->vehicleSet(false, [VehicleTypeEnum::PASSENGER_CAR->value]),
                RoadTypeEnum::ZONE->value,
            ),
            new SaveMeasureCommandConstraint(),
        );

        // Gabarit et matières dangereuses ne sont pas des critères de ZFE
        $this->validator->validate(
            $this->zfeMeasure(
                MeasureTypeEnum::NO_ENTRY->value,
                $this->vehicleSet(false, [
                    VehicleTypeEnum::CRITAIR->value,
                    VehicleTypeEnum::DIMENSIONS->value,
                    VehicleTypeEnum::HAZARDOUS_MATERIALS->value,
                ]),
                RoadTypeEnum::ZONE->value,
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->buildViolation('measure.vehicle_set.error.zfe_critair_required')->atPath('property.path.vehicleSet.restrictedTypes')
            ->buildNextViolation('measure.vehicle_set.error.zfe_restricted_types')->atPath('property.path.vehicleSet.restrictedTypes')
            ->assertRaised();
    }

    public function testZfeOnlyAcceptsZfeExemptions(): void
    {
        $accepted = $this->vehicleSet(false, [VehicleTypeEnum::CRITAIR->value]);
        $accepted->exemptedTypes = array_column(VehicleTypeEnum::zfeExemptedCases(), 'value');
        $this->validator->validate(
            $this->zfeMeasure(MeasureTypeEnum::NO_ENTRY->value, $accepted, RoadTypeEnum::ZONE->value),
            new SaveMeasureCommandConstraint(),
        );
        $this->assertNoViolation();

        // Les dérogations des autres arrêtés (taxis, vélos...) se décrivent dans « Autres »
        $refused = $this->vehicleSet(false, [VehicleTypeEnum::CRITAIR->value]);
        $refused->exemptedTypes = [VehicleTypeEnum::MILITARY->value, VehicleTypeEnum::TAXI->value];
        $this->validator->validate(
            $this->zfeMeasure(MeasureTypeEnum::NO_ENTRY->value, $refused, RoadTypeEnum::ZONE->value),
            new SaveMeasureCommandConstraint(),
        );

        $this->buildViolation('measure.vehicle_set.error.zfe_exempted_types')
            ->atPath('property.path.vehicleSet.exemptedTypes')
            ->assertRaised();
    }

    public function testZfeAcceptsEveryVehicleCategory(): void
    {
        $this->validator->validate(
            $this->zfeMeasure(
                MeasureTypeEnum::NO_ENTRY->value,
                $this->vehicleSet(false, array_column(VehicleTypeEnum::zfeRestrictedCases(), 'value')),
                RoadTypeEnum::WHOLE_CITY->value,
            ),
            new SaveMeasureCommandConstraint(),
        );

        $this->assertNoViolation();
    }

    public function testZfeRulesOnlyApplyToZfeRegulations(): void
    {
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder->method('isZfe')->willReturn(false);

        $command = $this->measure(MeasureTypeEnum::SPEED_LIMITATION->value, $this->namedStreet(DirectionEnum::BOTH->value));
        $command->regulationOrder = $regulationOrder;
        $command->vehicleSet = $this->vehicleSet(true);

        $this->validator->validate($command, new SaveMeasureCommandConstraint());

        $this->assertNoViolation();
    }

    public function testUnexpectedValue(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->validator->validate(new \stdClass(), new SaveMeasureCommandConstraint());
    }
}
