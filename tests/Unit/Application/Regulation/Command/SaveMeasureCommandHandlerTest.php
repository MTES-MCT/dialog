<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\Command;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\Exception\GeocodingFailureException;
use App\Application\Exception\GeocodingUnavailableException;
use App\Application\IdFactoryInterface;
use App\Application\Regulation\Command\Location\DeleteLocationCommand;
use App\Application\Regulation\Command\Location\SaveLocationCommand;
use App\Application\Regulation\Command\MapImage\WarmRegulationMapImageCacheCommand;
use App\Application\Regulation\Command\Period\DeletePeriodCommand;
use App\Application\Regulation\Command\Period\SavePeriodCommand;
use App\Application\Regulation\Command\SaveMeasureCommand;
use App\Application\Regulation\Command\SaveMeasureCommandHandler;
use App\Application\Regulation\Command\VehicleSet\SaveVehicleSetCommand;
use App\Domain\Condition\Period\Period;
use App\Domain\Condition\VehicleSet;
use App\Domain\Regulation\Enum\MeasureTypeEnum;
use App\Domain\Regulation\Location\Location;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrder;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\Repository\MeasureRepositoryInterface;
use App\Domain\User\Organization;
use PHPUnit\Framework\TestCase;

final class SaveMeasureCommandHandlerTest extends TestCase
{
    private $idFactory;
    private $measureRepository;
    private $commandBus;
    private $dateUtils;

    public function setUp(): void
    {
        $this->idFactory = $this->createMock(IdFactoryInterface::class);
        $this->measureRepository = $this->createMock(MeasureRepositoryInterface::class);
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->dateUtils = $this->createMock(DateUtilsInterface::class);
    }

    public function testCreate(): void
    {
        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('d035fec0-30f3-4134-95b9-d74c68eb53e3');

        $now = new \DateTimeImmutable('2023-06-13');
        $this->dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn($now);

        $createdPeriod = $this->createMock(Period::class);
        $createdLocation = $this->createMock(Location::class);
        $createdMeasure = $this->createMock(Measure::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $createdMeasure->method('getRegulationOrder')->willReturn($regulationOrder);

        $createdMeasure
            ->expects(self::once())
            ->method('addPeriod')
            ->with($createdPeriod);

        $createdMeasure
            ->expects(self::once())
            ->method('addLocation')
            ->with($createdLocation);

        $this->measureRepository
            ->expects(self::once())
            ->method('add')
            ->with(
                $this->equalTo(
                    new Measure(
                        uuid: 'd035fec0-30f3-4134-95b9-d74c68eb53e3',
                        regulationOrder: $regulationOrder,
                        type: MeasureTypeEnum::NO_ENTRY->value,
                        createdAt: $now,
                    ),
                ),
            )
            ->willReturn($createdMeasure);

        $periodCommand = new SavePeriodCommand();
        $locationCommand = new SaveLocationCommand();

        $handleMatcher = self::exactly(2);
        $this->commandBus
            ->expects($handleMatcher)
            ->method('handle')
            ->willReturnCallback(
                fn ($command) => match ($handleMatcher->numberOfInvocations()) {
                    1 => $this->assertEquals($periodCommand, $command) ?: $createdPeriod,
                    2 => $this->assertEquals($locationCommand, $command) ?: $createdLocation,
                },
            );

        $handler = new SaveMeasureCommandHandler(
            $this->idFactory,
            $this->measureRepository,
            $this->commandBus,
            $this->dateUtils,
        );

        $command = new SaveMeasureCommand($regulationOrder);
        $command->type = MeasureTypeEnum::NO_ENTRY->value;
        $command->periods = [$periodCommand];
        $command->locations = [$locationCommand];

        $result = $handler($command);

        $this->assertSame($createdMeasure, $result);
    }

    public function testCreateRejectingFailingLocationsStillFailsOnGeocodingOutage(): void
    {
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $this->measureRepository
            ->expects(self::once())
            ->method('add')
            ->willReturn($this->createMock(Measure::class));

        $notFoundLocationCommand = new SaveLocationCommand();
        $outageLocationCommand = new SaveLocationCommand();
        $notFound = new GeocodingFailureException('no result');
        $outage = new GeocodingUnavailableException('server error: HTTP 503');

        $this->commandBus
            ->expects(self::exactly(2))
            ->method('handle')
            ->willReturnCallback(static fn ($command) => throw ($command === $notFoundLocationCommand ? $notFound : $outage));

        $handler = new SaveMeasureCommandHandler(
            $this->idFactory,
            $this->measureRepository,
            $this->commandBus,
            $this->dateUtils,
        );

        $command = new SaveMeasureCommand($regulationOrder);
        $command->type = MeasureTypeEnum::NO_ENTRY->value;
        $command->locations = [$notFoundLocationCommand, $outageLocationCommand];
        $command->rejectFailingLocations = true;

        try {
            $handler($command);
            $this->fail('Expected GeocodingUnavailableException');
        } catch (GeocodingUnavailableException $e) {
            $this->assertSame($outage, $e);
        }

        // La donnée introuvable est rejetée, la panne ne l'est pas.
        $this->assertSame([0 => $notFound], $command->rejectedLocations);
    }

    public function testCreateWithCreatedCommand(): void
    {
        $createdAt = new \DateTimeImmutable('2023-06-12');

        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('d035fec0-30f3-4134-95b9-d74c68eb53e3');
        $this->dateUtils
            ->expects(self::never())
            ->method('getNow');

        $createdPeriod = $this->createMock(Period::class);
        $createdMeasure = $this->createMock(Measure::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $createdMeasure->method('getRegulationOrder')->willReturn($regulationOrder);

        $createdMeasure
            ->expects(self::once())
            ->method('addPeriod')
            ->with($createdPeriod);

        $this->measureRepository
            ->expects(self::once())
            ->method('add')
            ->with(
                $this->equalTo(
                    new Measure(
                        uuid: 'd035fec0-30f3-4134-95b9-d74c68eb53e3',
                        regulationOrder: $regulationOrder,
                        type: MeasureTypeEnum::NO_ENTRY->value,
                        createdAt: $createdAt,
                    ),
                ),
            )
            ->willReturn($createdMeasure);

        $periodCommand = new SavePeriodCommand();
        $periodCommand->measure = $createdMeasure;
        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($periodCommand))
            ->willReturn($createdPeriod);

        $handler = new SaveMeasureCommandHandler(
            $this->idFactory,
            $this->measureRepository,
            $this->commandBus,
            $this->dateUtils,
        );

        $command = new SaveMeasureCommand($regulationOrder);
        $command->type = MeasureTypeEnum::NO_ENTRY->value;
        $command->createdAt = $createdAt;
        $command->periods = [$periodCommand];

        $result = $handler($command);

        $this->assertSame($createdMeasure, $result);
    }

    public function testCreateWithVehicleSet(): void
    {
        $this->idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('d035fec0-30f3-4134-95b9-d74c68eb53e3');

        $now = new \DateTimeImmutable('2023-06-13');
        $this->dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn($now);

        $createdVehicleSet = $this->createMock(VehicleSet::class);
        $createdMeasure = $this->createMock(Measure::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $createdMeasure->method('getRegulationOrder')->willReturn($regulationOrder);

        $createdMeasure
            ->expects(self::once())
            ->method('setVehicleSet')
            ->with($createdVehicleSet);

        $this->measureRepository
            ->expects(self::once())
            ->method('add')
            ->with(
                $this->equalTo(
                    new Measure(
                        uuid: 'd035fec0-30f3-4134-95b9-d74c68eb53e3',
                        regulationOrder: $regulationOrder,
                        type: MeasureTypeEnum::NO_ENTRY->value,
                        createdAt: $now,
                    ),
                ),
            )
            ->willReturn($createdMeasure);

        $vehicleSetCommand = new SaveVehicleSetCommand();
        $vehicleSetCommand->measure = $createdMeasure;
        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($vehicleSetCommand))
            ->willReturn($createdVehicleSet);

        $handler = new SaveMeasureCommandHandler(
            $this->idFactory,
            $this->measureRepository,
            $this->commandBus,
            $this->dateUtils,
        );

        $command = new SaveMeasureCommand($regulationOrder);
        $command->type = MeasureTypeEnum::NO_ENTRY->value;
        $command->vehicleSet = $vehicleSetCommand;

        $result = $handler($command);

        $this->assertSame($createdMeasure, $result);
    }

    public function testCreateDispatchesMapWarmupWhenRegulationOrderRecordExists(): void
    {
        $this->idFactory->method('make')->willReturn('d035fec0-30f3-4134-95b9-d74c68eb53e3');
        $this->dateUtils->method('getNow')->willReturn(new \DateTimeImmutable('2023-06-13'));

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord->method('getUuid')->willReturn('record-uuid');

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder->method('getRegulationOrderRecord')->willReturn($regulationOrderRecord);

        $createdMeasure = $this->createMock(Measure::class);
        $createdMeasure->method('getRegulationOrder')->willReturn($regulationOrder);

        $this->measureRepository->method('add')->willReturn($createdMeasure);

        $this->commandBus
            ->expects(self::once())
            ->method('dispatchAsync')
            ->with($this->equalTo(new WarmRegulationMapImageCacheCommand('record-uuid')));

        $handler = new SaveMeasureCommandHandler(
            $this->idFactory,
            $this->measureRepository,
            $this->commandBus,
            $this->dateUtils,
        );

        $command = new SaveMeasureCommand($regulationOrder);
        $command->type = MeasureTypeEnum::NO_ENTRY->value;

        $handler($command);
    }

    public function testUpdate(): void
    {
        $organization = $this->createMock(Organization::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $measure = $this->createMock(Measure::class);

        $this->idFactory
            ->expects(self::never())
            ->method('make');

        $this->dateUtils
            ->expects(self::never())
            ->method('getNow');

        $period1 = $this->createMock(Period::class);
        $period1
            ->expects(self::exactly(2))
            ->method('getUuid')
            ->willReturn('e7ceb504-e6d2-43b7-9e1f-43f4baa17907');

        $period2 = $this->createMock(Period::class);
        $period2
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('28accfd6-d896-4ed9-96a3-1754f288f511');

        $location1 = $this->createMock(Location::class);
        $location1
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('065af978-a0f0-7cf8-8000-ce7f83c57ca3');
        $location1
            ->expects(self::any())
            ->method('getMeasure')
            ->willReturn($measure);
        $measure
            ->expects(self::any())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);
        $regulationOrder
            ->expects(self::any())
            ->method('getRegulationOrderRecord')
            ->willReturn($regulationOrderRecord);
        $regulationOrderRecord
            ->expects(self::any())
            ->method('getOrganization')
            ->willReturn($organization);

        $location2 = $this->createMock(Location::class);
        $location2
            ->expects(self::exactly(3))
            ->method('getUuid')
            ->willReturn('065af992-ecb9-7afd-8000-a1ac6e020f2f');
        $location2
            ->expects(self::any())
            ->method('getMeasure')
            ->willReturn($measure);

        $measure = $this->createMock(Measure::class);
        $regulationOrder = $this->createMock(RegulationOrder::class);
        $measure->method('getRegulationOrder')->willReturn($regulationOrder);

        $measure
            ->expects(self::once())
            ->method('getCreatedAt')
            ->willReturn(new \DateTimeImmutable('2023-06-01'));

        $measure
            ->expects(self::once())
            ->method('update')
            ->with(MeasureTypeEnum::NO_ENTRY->value);

        $measure
            ->expects(self::exactly(2))
            ->method('getPeriods')
            ->willReturn([$period1, $period2]);

        $measure
            ->expects(self::exactly(2))
            ->method('getLocations')
            ->willReturn([$location1, $location2]);

        $measure
            ->expects(self::once())
            ->method('setVehicleSet')
            ->with(null);

        $measure
            ->expects(self::once())
            ->method('removePeriod')
            ->with($period2);

        $measure
            ->expects(self::once())
            ->method('removeLocation')
            ->with($location1);

        $this->measureRepository
            ->expects(self::never())
            ->method('add');

        $periodCommand1 = new SavePeriodCommand($period1);
        $locationCommand2 = new SaveLocationCommand($location2);
        $matcher = self::exactly(4);

        $this->commandBus
            ->expects($matcher)
            ->method('handle')->willReturnCallback(function (...$parameters) use ($matcher, $periodCommand1, $period2, $locationCommand2, $location1, $location2) {
                if ($matcher->numberOfInvocations() === 1) {
                    $this->assertEquals($periodCommand1, $parameters[0]);

                    return null;
                }
                if ($matcher->numberOfInvocations() === 2) {
                    $this->assertEquals(new DeletePeriodCommand($period2), $parameters[0]);

                    return null;
                }
                if ($matcher->numberOfInvocations() === 3) {
                    $this->assertEquals($locationCommand2, $parameters[0]);

                    return $location2;
                }
                if ($matcher->numberOfInvocations() === 4) {
                    $this->assertEquals(new DeleteLocationCommand($location1), $parameters[0]);

                    return null;
                }
            });

        $handler = new SaveMeasureCommandHandler(
            $this->idFactory,
            $this->measureRepository,
            $this->commandBus,
            $this->dateUtils,
        );

        $command = SaveMeasureCommand::create($regulationOrder, $measure);
        $command->type = MeasureTypeEnum::NO_ENTRY->value;
        $command->vehicleSet = null; // Removes vehicle set
        $command->periods = [$periodCommand1]; // Removes period2.
        $command->locations = [$locationCommand2]; // Removes location1.

        $result = $handler($command);

        $this->assertSame($measure, $result);
    }
}
