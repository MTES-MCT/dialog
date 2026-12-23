<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\IdFactoryInterface;
use App\Application\Regulation\ApiMeasuresSaver;
use App\Application\Regulation\Command\Location\SaveLocationCommand;
use App\Application\Regulation\Command\SaveMeasureCommand;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrder;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\RejectedLocation;
use App\Domain\Regulation\Repository\MeasureRepositoryInterface;
use App\Domain\Regulation\Repository\RejectedLocationRepositoryInterface;
use App\Domain\User\Organization;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ApiMeasuresSaverTest extends TestCase
{
    private MockObject $commandBus;
    private MockObject $objectMapper;
    private MockObject $measureRepository;
    private MockObject $rejectedLocationRepository;
    private MockObject $idFactory;
    private MockObject $dateUtils;
    private MockObject&RegulationOrder $regulationOrder;
    private MockObject&RegulationOrderRecord $regulationOrderRecord;
    private MockObject&Organization $organization;
    private ApiMeasuresSaver $saver;

    protected function setUp(): void
    {
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->objectMapper = $this->createMock(ObjectMapperInterface::class);
        $this->measureRepository = $this->createMock(MeasureRepositoryInterface::class);
        $this->rejectedLocationRepository = $this->createMock(RejectedLocationRepositoryInterface::class);
        $this->idFactory = $this->createMock(IdFactoryInterface::class);
        $this->dateUtils = $this->createMock(DateUtilsInterface::class);
        $this->regulationOrder = $this->createMock(RegulationOrder::class);
        $this->regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $this->regulationOrderRecord->method('getRegulationOrder')->willReturn($this->regulationOrder);
        $this->regulationOrderRecord->method('getUuid')->willReturn('8d7bb2a0-8ae6-4ab8-9bb7-0f4a8e4e7c0a');
        $this->organization = $this->createMock(Organization::class);

        $this->saver = new ApiMeasuresSaver(
            $this->commandBus,
            $this->objectMapper,
            $this->measureRepository,
            $this->rejectedLocationRepository,
            $this->idFactory,
            $this->dateUtils,
            $this->createMock(TranslatorInterface::class),
        );
    }

    private function mapLocations(int $count): void
    {
        $this->objectMapper
            ->expects(self::once())
            ->method('map')
            ->willReturnCallback(static function (object $dto, SaveMeasureCommand $command) use ($count): SaveMeasureCommand {
                $command->locations = [];

                for ($i = 0; $i < $count; ++$i) {
                    $command->locations[] = new SaveLocationCommand();
                }

                return $command;
            });
    }

    public function testMeasureErrorWithoutLocationsFailsTheRegulation(): void
    {
        $this->mapLocations(0);
        $exception = new ValidationFailedException(
            new \stdClass(),
            new ConstraintViolationList([new ConstraintViolation('Cette valeur ne doit pas être vide.', null, [], null, 'locations', null)]),
        );

        $this->commandBus->expects(self::once())->method('handle')->willThrowException($exception);
        $this->rejectedLocationRepository->expects(self::never())->method('add');
        $this->rejectedLocationRepository->expects(self::never())->method('deleteByRegulationOrderRecordUuid');

        $this->expectExceptionObject($exception);

        $this->saver->save($this->regulationOrderRecord, $this->organization, [new \stdClass()], [['type' => 'noEntry', 'locations' => []]], true);
    }

    public function testLocationRejectedWithValidationErrorDuringHandling(): void
    {
        $this->mapLocations(2);
        $measure = $this->createMock(Measure::class);
        $now = new \DateTimeImmutable('2026-12-01 12:00:00');
        $rawLocation = ['roadType' => 'lane', 'namedStreet' => ['roadName' => '']];

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->willReturnCallback(static function (SaveMeasureCommand $command) use ($measure): Measure {
                $command->rejectedLocations[1] = new ValidationFailedException(
                    new \stdClass(),
                    new ConstraintViolationList([
                        new ConstraintViolation('Voie invalide.', null, [], null, 'namedStreet.roadName', null),
                        new ConstraintViolation('Localisation invalide.', null, [], null, '', null),
                    ]),
                );

                return $measure;
            });

        $this->measureRepository->expects(self::never())->method('delete');
        $this->regulationOrder->expects(self::once())->method('addMeasure')->with($measure);
        $this->rejectedLocationRepository
            ->expects(self::once())
            ->method('deleteByRegulationOrderRecordUuid')
            ->with('8d7bb2a0-8ae6-4ab8-9bb7-0f4a8e4e7c0a');
        $this->idFactory->expects(self::once())->method('make')->willReturn('0b1f3e53-5c1b-4b33-8b57-9a4b0e3e1d2f');
        $this->dateUtils->expects(self::once())->method('getNow')->willReturn($now);
        $this->rejectedLocationRepository
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(function (RejectedLocation $rejectedLocation) use ($rawLocation, $now): bool {
                $this->assertSame(0, $rejectedLocation->getMeasureIndex());
                $this->assertSame(1, $rejectedLocation->getLocationIndex());
                $this->assertSame($rawLocation, $rejectedLocation->getLocation());
                $this->assertSame(['type' => 'noEntry'], $rejectedLocation->getMeasure());
                $this->assertSame([
                    ['propertyPath' => 'measures[0].locations[1].namedStreet.roadName', 'title' => 'Voie invalide.'],
                    ['propertyPath' => 'measures[0].locations[1]', 'title' => 'Localisation invalide.'],
                ], $rejectedLocation->getErrors());
                $this->assertSame($now, $rejectedLocation->getCreatedAt());

                return true;
            }));

        $this->saver->save(
            $this->regulationOrderRecord,
            $this->organization,
            [new \stdClass()],
            [['type' => 'noEntry', 'locations' => [['roadType' => 'lane'], $rawLocation]]],
            true,
        );
    }
}
