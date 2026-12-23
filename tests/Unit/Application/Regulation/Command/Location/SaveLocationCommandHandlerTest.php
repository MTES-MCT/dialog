<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\Command\Location;

use App\Application\CommandBusInterface;
use App\Application\Exception\OrganizationCannotInterveneOnGeometryException;
use App\Application\Exception\ZoneWithoutStreetsException;
use App\Application\IdFactoryInterface;
use App\Application\QueryBusInterface;
use App\Application\Regulation\Command\Location\DeleteNamedStreetCommand;
use App\Application\Regulation\Command\Location\DeleteNumberedRoadCommand;
use App\Application\Regulation\Command\Location\DeleteRawGeoJSONCommand;
use App\Application\Regulation\Command\Location\SaveLocationCommand;
use App\Application\Regulation\Command\Location\SaveLocationCommandHandler;
use App\Application\Regulation\Command\Location\SaveNamedStreetCommand;
use App\Application\Regulation\Command\Location\SaveNumberedRoadCommand;
use App\Application\Regulation\Command\Location\SaveRawGeoJSONCommand;
use App\Application\Regulation\Command\Location\SaveWholeCityCommand;
use App\Application\Regulation\Command\Location\SaveWholeCityExceptionCommand;
use App\Application\Regulation\Command\Location\SaveZoneCommand;
use App\Application\Regulation\LocationGeometryChecker;
use App\Application\Regulation\Query\Location\GetNamedStreetGeometryQuery;
use App\Application\Regulation\Query\Location\GetNumberedRoadGeometryQuery;
use App\Application\Regulation\Query\Location\GetRawGeoJSONGeometryQuery;
use App\Application\Regulation\Query\Location\GetWholeCityGeometryQuery;
use App\Application\Regulation\Query\Location\GetZoneGeometryQuery;
use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\Location\Location;
use App\Domain\Regulation\Location\NamedStreet;
use App\Domain\Regulation\Location\NumberedRoad;
use App\Domain\Regulation\Location\RawGeoJSON;
use App\Domain\Regulation\Location\WholeCityException;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrder;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\Repository\LocationRepositoryInterface;
use App\Domain\Regulation\Specification\CanOrganizationInterveneOnGeometry;
use App\Domain\User\Organization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SaveLocationCommandHandlerTest extends TestCase
{
    private $commandBus;
    private $queryBus;
    private $locationRepository;
    private $idFactory;
    private $canOrganizationInterveneOnGeometry;
    private $organization;

    public function setUp(): void
    {
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->queryBus = $this->createMock(QueryBusInterface::class);
        $this->locationRepository = $this->createMock(LocationRepositoryInterface::class);
        $this->idFactory = $this->createMock(IdFactoryInterface::class);
        $this->canOrganizationInterveneOnGeometry = $this->createMock(CanOrganizationInterveneOnGeometry::class);
        $this->organization = $this->createMock(Organization::class);
    }

    public static function provideTestCreateNumberedRoad(): array
    {
        return [
            ['roadType' => RoadTypeEnum::DEPARTMENTAL_ROAD->value],
            ['roadType' => RoadTypeEnum::NATIONAL_ROAD->value],
        ];
    }

    #[DataProvider('provideTestCreateNumberedRoad')]
    public function testCreateNumberedRoad(string $roadType): void
    {
        $this->organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $createdLocation = $this->createMock(Location::class);
        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::once())
            ->method('addLocation')
            ->with($createdLocation);

        $numberedRoadCommand = new SaveNumberedRoadCommand();

        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('7fb74c5d-069b-4027-b994-7545bb0942d0');

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNumberedRoadGeometryQuery($numberedRoadCommand))
            ->willReturn('geometry');

        $this->locationRepository
            ->expects(self::once())
            ->method('add')
            ->with(new Location(
                uuid: '7fb74c5d-069b-4027-b994-7545bb0942d0',
                measure: $measure,
                roadType: $roadType,
                geometry: 'geometry',
            ))
            ->willReturn($createdLocation);

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(true);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($numberedRoadCommand));

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );
        $command = new SaveLocationCommand();
        $command->measure = $measure;
        $command->roadType = $roadType;
        $command->organization = $this->organization;
        $command->assignNumberedRoad($numberedRoadCommand);

        $result = $handler($command);

        $this->assertSame($createdLocation, $result);
    }

    public function testCreateNamedStreet(): void
    {
        $this->organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $createdLocation = $this->createMock(Location::class);
        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::once())
            ->method('addLocation')
            ->with($createdLocation);

        $namedStreetCommand = new SaveNamedStreetCommand();

        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('7fb74c5d-069b-4027-b994-7545bb0942d0');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(true);

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNamedStreetGeometryQuery($namedStreetCommand))
            ->willReturn('geometry');

        $this->locationRepository
            ->expects(self::once())
            ->method('add')
            ->with(new Location(
                uuid: '7fb74c5d-069b-4027-b994-7545bb0942d0',
                measure: $measure,
                roadType: RoadTypeEnum::LANE->value,
                geometry: 'geometry',
            ))
            ->willReturn($createdLocation);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($namedStreetCommand));

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );
        $command = new SaveLocationCommand();
        $command->measure = $measure;
        $command->organization = $this->organization;
        $command->roadType = RoadTypeEnum::LANE->value;
        $command->namedStreet = $namedStreetCommand;

        $result = $handler($command);

        $this->assertSame($createdLocation, $result);
    }

    public function testCreateLocationWithGeometryThatOrganizationCannotInterveneOn(): void
    {
        $this->expectException(OrganizationCannotInterveneOnGeometryException::class);

        $this->organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $measure = $this->createMock(Measure::class);

        $namedStreetCommand = new SaveNamedStreetCommand();

        $this->idFactory
            ->expects(self::never())
            ->method('make');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(false);

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNamedStreetGeometryQuery($namedStreetCommand))
            ->willReturn('geometry');

        $this->locationRepository
            ->expects(self::never())
            ->method('add');

        $this->commandBus
            ->expects(self::never())
            ->method('handle');

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );
        $command = new SaveLocationCommand();
        $command->measure = $measure;
        $command->organization = $this->organization;
        $command->roadType = RoadTypeEnum::LANE->value;
        $command->namedStreet = $namedStreetCommand;

        $result = $handler($command);

        $this->assertSame($createdLocation, $result);
    }

    public function testCreateRawGeoJSON(): void
    {
        $this->organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $createdLocation = $this->createMock(Location::class);
        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::once())
            ->method('addLocation')
            ->with($createdLocation);

        $rawGeoJSONCommand = new SaveRawGeoJSONCommand();
        $rawGeoJSONCommand->label = 'Evénement spécial';
        $rawGeoJSONCommand->geometry = '<geometry>';

        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('7fb74c5d-069b-4027-b994-7545bb0942d0');

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetRawGeoJSONGeometryQuery($rawGeoJSONCommand))
            ->willReturn('<geometry>');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', '<geometry>')
            ->willReturn(true);

        $this->locationRepository
            ->expects(self::once())
            ->method('add')
            ->with(new Location(
                uuid: '7fb74c5d-069b-4027-b994-7545bb0942d0',
                measure: $measure,
                roadType: RoadTypeEnum::RAW_GEOJSON->value,
                geometry: '<geometry>',
            ))
            ->willReturn($createdLocation);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($rawGeoJSONCommand));

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );
        $command = new SaveLocationCommand();
        $command->measure = $measure;
        $command->roadType = RoadTypeEnum::RAW_GEOJSON->value;
        $command->rawGeoJSON = $rawGeoJSONCommand;
        $command->organization = $this->organization;

        $result = $handler($command);

        $this->assertSame($createdLocation, $result);
    }

    public function testCreateZoneChecksCompetenceOnDrawnPolygon(): void
    {
        // Régression #2055 : la compétence doit être vérifiée sur le polygone dessiné, pas
        // sur les tronçons calculés (une géométrie de tronçons vide ferait toujours échouer
        // ST_Intersects et l'enregistrement serait refusé à tort).
        $this->organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $createdLocation = $this->createMock(Location::class);
        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::once())
            ->method('addLocation')
            ->with($createdLocation);

        $zoneCommand = new SaveZoneCommand();
        $zoneCommand->label = 'Quartier de la gare';
        $zoneCommand->geometry = '<polygone dessiné>';

        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('7fb74c5d-069b-4027-b994-7545bb0942d0');

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetZoneGeometryQuery($zoneCommand))
            ->willReturn('<tronçons couverts>');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', '<polygone dessiné>')
            ->willReturn(true);

        $this->locationRepository
            ->expects(self::once())
            ->method('add')
            ->with(new Location(
                uuid: '7fb74c5d-069b-4027-b994-7545bb0942d0',
                measure: $measure,
                roadType: RoadTypeEnum::ZONE->value,
                geometry: '<tronçons couverts>',
            ))
            ->willReturn($createdLocation);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($zoneCommand));

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );
        $command = new SaveLocationCommand();
        $command->measure = $measure;
        $command->roadType = RoadTypeEnum::ZONE->value;
        $command->zone = $zoneCommand;
        $command->organization = $this->organization;

        $result = $handler($command);

        $this->assertSame($createdLocation, $result);
    }

    public function testCreateZoneWithoutStreetsIsRejected(): void
    {
        // Une zone dont le périmètre ne contient aucune rue (ex : un parking) produit une
        // géométrie de tronçons vide : l'enregistrement doit être refusé avec une erreur dédiée.
        $this->expectException(ZoneWithoutStreetsException::class);

        $this->organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::never())
            ->method('addLocation');

        $zoneCommand = new SaveZoneCommand();
        $zoneCommand->label = 'Parking MMS';
        $zoneCommand->geometry = '<polygone dessiné>';

        $this->idFactory
            ->expects(self::never())
            ->method('make');

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetZoneGeometryQuery($zoneCommand))
            ->willReturn('{"type":"GeometryCollection","geometries":[]}');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', '<polygone dessiné>')
            ->willReturn(true);

        $this->locationRepository
            ->expects(self::never())
            ->method('add');

        $this->commandBus
            ->expects(self::never())
            ->method('handle');

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );
        $command = new SaveLocationCommand();
        $command->measure = $measure;
        $command->roadType = RoadTypeEnum::ZONE->value;
        $command->zone = $zoneCommand;
        $command->organization = $this->organization;

        $handler($command);
    }

    public function testUpdateNumberedRoadWithNamedStreetDeletion(): void
    {
        $namedStreet = $this->createMock(NamedStreet::class);
        $measure = $this->createMock(Measure::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $organization = $this->createMock(Organization::class);
        $organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);
        $measure
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);
        $regulationOrder
            ->expects(self::once())
            ->method('getRegulationOrderRecord')
            ->willReturn($regulationOrderRecord);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization);
        $location
            ->expects(self::exactly(3))
            ->method('getNamedStreet')
            ->willReturn($namedStreet);
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);
        $location
            ->expects(self::once())
            ->method('update')
            ->with(RoadTypeEnum::DEPARTMENTAL_ROAD->value, 'geometry');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(true);

        $numberedRoadCommand = new SaveNumberedRoadCommand();
        $numberedRoadCommand->location = $location;
        $numberedRoadCommand->roadType = RoadTypeEnum::DEPARTMENTAL_ROAD->value;

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNumberedRoadGeometryQuery($numberedRoadCommand, $location))
            ->willReturn('geometry');

        $matcher = self::exactly(2);
        $this->commandBus
            ->expects($matcher)
            ->method('handle')
            ->willReturnCallback(
                fn ($command) => match ($matcher->numberOfInvocations()) {
                    1 => $this->assertEquals($numberedRoadCommand, $command) ?: $location,
                    2 => $this->assertEquals(new DeleteNamedStreetCommand($namedStreet), $command),
                },
            );

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );

        $command = new SaveLocationCommand($location);
        $command->namedStreet = null;
        $command->roadType = RoadTypeEnum::DEPARTMENTAL_ROAD->value;
        $command->assignNumberedRoad($numberedRoadCommand);

        $result = $handler($command);

        $this->assertSame($location, $result);
    }

    public function testUpdateNamedStreetWithNumberedRoadDelation(): void
    {
        $numberedRoad = $this->createMock(NumberedRoad::class);
        $measure = $this->createMock(Measure::class);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $organization = $this->createMock(Organization::class);
        $organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);
        $measure
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);
        $regulationOrder
            ->expects(self::once())
            ->method('getRegulationOrderRecord')
            ->willReturn($regulationOrderRecord);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization);
        $location
            ->expects(self::exactly(3))
            ->method('getNumberedRoad')
            ->willReturn($numberedRoad);
        $location
            ->expects(self::once())
            ->method('update')
            ->with(RoadTypeEnum::LANE->value, 'geometry');
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(true);

        $namedStreetCommand = new SaveNamedStreetCommand();
        $namedStreetCommand->roadType = RoadTypeEnum::LANE->value;
        $namedStreetCommand->location = $location;

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNamedStreetGeometryQuery($namedStreetCommand, $location))
            ->willReturn('geometry');

        $matcher = self::exactly(2);
        $this->commandBus
            ->expects($matcher)
            ->method('handle')
            ->willReturnCallback(
                fn ($command) => match ($matcher->numberOfInvocations()) {
                    1 => $this->assertEquals($namedStreetCommand, $command) ?: $location,
                    2 => $this->assertEquals(new DeleteNumberedRoadCommand($numberedRoad), $command),
                },
            );

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );

        $command = new SaveLocationCommand($location);
        $command->roadType = RoadTypeEnum::LANE->value;
        $command->namedStreet = $namedStreetCommand;

        $result = $handler($command);

        $this->assertSame($location, $result);
    }

    public function testUpdateNamedStreetWithRawGeoJSONDelation(): void
    {
        $rawGeoJSON = $this->createMock(RawGeoJSON::class);
        $measure = $this->createMock(Measure::class);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $organization = $this->createMock(Organization::class);
        $organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);
        $measure
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);
        $regulationOrder
            ->expects(self::once())
            ->method('getRegulationOrderRecord')
            ->willReturn($regulationOrderRecord);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization);
        $location
            ->expects(self::exactly(3))
            ->method('getRawGeoJSON')
            ->willReturn($rawGeoJSON);
        $location
            ->expects(self::once())
            ->method('update')
            ->with(RoadTypeEnum::LANE->value, 'geometry');
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);

        $namedStreetCommand = new SaveNamedStreetCommand();
        $namedStreetCommand->roadType = RoadTypeEnum::LANE->value;
        $namedStreetCommand->location = $location;

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNamedStreetGeometryQuery($namedStreetCommand, $location))
            ->willReturn('geometry');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(true);

        $matcher = self::exactly(2);
        $this->commandBus
            ->expects($matcher)
            ->method('handle')
            ->willReturnCallback(
                fn ($command) => match ($matcher->numberOfInvocations()) {
                    1 => $this->assertEquals($namedStreetCommand, $command) ?: $location,
                    2 => $this->assertEquals(new DeleteRawGeoJSONCommand($rawGeoJSON), $command),
                },
            );

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );

        $command = new SaveLocationCommand($location);
        $command->roadType = RoadTypeEnum::LANE->value;
        $command->namedStreet = $namedStreetCommand;

        $result = $handler($command);

        $this->assertSame($location, $result);
    }

    public function testUpdateCannotOrganizationInterveneOnGeometry(): void
    {
        $this->expectException(OrganizationCannotInterveneOnGeometryException::class);
        $rawGeoJSON = $this->createMock(RawGeoJSON::class);
        $measure = $this->createMock(Measure::class);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $organization = $this->createMock(Organization::class);
        $organization
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);
        $measure
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);
        $regulationOrder
            ->expects(self::once())
            ->method('getRegulationOrderRecord')
            ->willReturn($regulationOrderRecord);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization);

        $location
            ->expects(self::exactly(2))
            ->method('getRawGeoJSON')
            ->willReturn($rawGeoJSON);
        $location
            ->expects(self::never())
            ->method('update');
        $location
            ->expects(self::once())
            ->method('getMeasure')
            ->willReturn($measure);

        $namedStreetCommand = new SaveNamedStreetCommand();
        $namedStreetCommand->roadType = RoadTypeEnum::LANE->value;
        $namedStreetCommand->location = $location;

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetNamedStreetGeometryQuery($namedStreetCommand, $location))
            ->willReturn('geometry');

        $this->canOrganizationInterveneOnGeometry
            ->expects(self::once())
            ->method('isSatisfiedBy')
            ->with('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de', 'geometry')
            ->willReturn(false);

        $this->commandBus
            ->expects(self::never())
            ->method('handle');

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );

        $command = new SaveLocationCommand($location);
        $command->roadType = RoadTypeEnum::LANE->value;
        $command->namedStreet = $namedStreetCommand;

        $result = $handler($command);

        $this->assertSame($location, $result);
    }

    public function testUpdateWholeCityReusesUnchangedExceptionGeometry(): void
    {
        $this->organization
            ->method('getUuid')
            ->willReturn('71d3dd7c-c6e9-4058-8948-0b4d8c6f15de');

        $location = $this->createMock(Location::class);
        $measure = $this->createMock(Measure::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $location->method('getMeasure')->willReturn($measure);
        $measure->method('getRegulationOrder')->willReturn($regulationOrder);
        $regulationOrder->method('getRegulationOrderRecord')->willReturn($regulationOrderRecord);
        $regulationOrderRecord->method('getOrganization')->willReturn($this->organization);

        // Ordre des clés identique à SaveNumberedRoadCommand::toData() pour une signature stable.
        $data = [
            'administrator' => 'Ardèche',
            'roadNumber' => 'D906',
            'fromDepartmentCode' => null,
            'fromPointNumber' => '34',
            'fromAbscissa' => 100,
            'fromSide' => 'U',
            'toDepartmentCode' => null,
            'toPointNumber' => '35',
            'toAbscissa' => 650,
            'toSide' => 'U',
            'direction' => DirectionEnum::BOTH->value,
        ];
        $existingException = new WholeCityException(
            uuid: '3d0e8281-daaa-4179-9c17-11e88d1c721c',
            location: $location,
            roadType: RoadTypeEnum::DEPARTMENTAL_ROAD->value,
            label: 'D906',
            geometry: '<géométrie exception>',
            data: $data,
        );

        $location->method('getExceptions')->willReturn([$existingException]);
        $location->expects(self::once())->method('removeException')->with($existingException);
        $location->expects(self::once())->method('update')->with(RoadTypeEnum::WHOLE_CITY->value, '<géométrie ville>');
        $location->expects(self::once())->method('setWholeCity')->with('93070', 'Saint-Ouen-sur-Seine');
        // La géométrie stockée de l'exception inchangée est réutilisée telle quelle.
        $location->expects(self::once())->method('addException')->with(self::callback(
            fn (WholeCityException $exception) => $exception->getGeometry() === '<géométrie exception>'
                && $exception->getRoadType() === RoadTypeEnum::DEPARTMENTAL_ROAD->value
                && $exception->getData() === $data,
        ));

        $wholeCityCommand = new SaveWholeCityCommand();
        $wholeCityCommand->roadType = RoadTypeEnum::WHOLE_CITY->value;
        $wholeCityCommand->cityCode = '93070';
        $wholeCityCommand->cityLabel = 'Saint-Ouen-sur-Seine';
        $wholeCityCommand->exceptions = [new SaveWholeCityExceptionCommand($existingException)];

        $command = new SaveLocationCommand($location);
        $command->roadType = RoadTypeEnum::WHOLE_CITY->value;
        $command->wholeCity = $wholeCityCommand;

        // Un seul géocodage : celui de la géométrie de la ville. L'exception inchangée
        // (même signature) ne repasse pas par le bus de requêtes.
        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(self::isInstanceOf(GetWholeCityGeometryQuery::class))
            ->willReturn('<géométrie ville>');

        $this->canOrganizationInterveneOnGeometry->method('isSatisfiedBy')->willReturn(true);
        $this->idFactory->method('make')->willReturn('20438789-1e79-4f60-b8c9-4cb6ecd2a9dd');
        $this->commandBus->expects(self::never())->method('handle');

        $handler = new SaveLocationCommandHandler(
            $this->commandBus,
            $this->queryBus,
            $this->locationRepository,
            $this->idFactory,
            new LocationGeometryChecker($this->canOrganizationInterveneOnGeometry),
        );

        $this->assertSame($location, $handler($command));
    }
}
