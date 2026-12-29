<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\Command;

use App\Application\CommandBusInterface;
use App\Application\IdFactoryInterface;
use App\Application\QueryBusInterface;
use App\Application\Regulation\Command\CreateRegulationOrderHistoryCommand;
use App\Application\Regulation\Command\SaveRegulationGeneralInfoCommand;
use App\Application\Regulation\Command\SaveRegulationGeneralInfoCommandHandler;
use App\Application\Regulation\Query\RegulationOrderTemplate\GetRegulationOrderTemplateQuery;
use App\Domain\Condition\Period\Period;
use App\Domain\Regulation\Enum\ActionTypeEnum;
use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordSourceEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrder;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\RegulationOrderTemplate;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use App\Domain\Regulation\Repository\RegulationOrderRepositoryInterface;
use App\Domain\User\Organization;
use PHPUnit\Framework\TestCase;

final class SaveRegulationGeneralInfoCommandHandlerTest extends TestCase
{
    private $idFactory;
    private $regulationOrderRecordRepository;
    private $regulationOrderRepository;
    private $queryBus;
    private $organization;
    private $regulationOrderTemplate;
    private $commandBus;

    public function setUp(): void
    {
        $this->idFactory = $this->createMock(IdFactoryInterface::class);
        $this->regulationOrderRecordRepository = $this->createMock(RegulationOrderRecordRepositoryInterface::class);
        $this->regulationOrderRepository = $this->createMock(RegulationOrderRepositoryInterface::class);
        $this->queryBus = $this->createMock(QueryBusInterface::class);
        $this->organization = $this->createMock(Organization::class);
        $this->regulationOrderTemplate = $this->createMock(RegulationOrderTemplate::class);
        $this->commandBus = $this->createMock(CommandBusInterface::class);
    }

    public function testCreate(): void
    {
        $now = new \DateTimeImmutable('2022-01-09');

        $this->idFactory
            ->expects(self::exactly(2))
            ->method('make')
            ->willReturn(
                'd035fec0-30f3-4134-95b9-d74c68eb53e3',
                'f40f95eb-a7dd-4232-9f03-2db10f04f37f',
            );

        $createdRegulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $createdRegulationOrder = $this->createMock(RegulationOrder::class);

        $this->regulationOrderRepository
            ->expects(self::once())
            ->method('add')
            ->with(
                $this->equalTo(
                    new RegulationOrder(
                        uuid: 'd035fec0-30f3-4134-95b9-d74c68eb53e3',
                        identifier: 'FO2/2023',
                        category: RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
                        title: 'Interdiction de circuler',
                        subject: RegulationSubjectEnum::ROAD_MAINTENANCE->value,
                    ),
                ),
            )
            ->willReturn($createdRegulationOrder);

        $this->queryBus
            ->expects(self::never())
            ->method('handle');

        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('add')
            ->with(
                $this->equalTo(
                    new RegulationOrderRecord(
                        uuid: 'f40f95eb-a7dd-4232-9f03-2db10f04f37f',
                        source: RegulationOrderRecordSourceEnum::DIALOG->value,
                        status: RegulationOrderRecordStatusEnum::DRAFT->value,
                        regulationOrder: $createdRegulationOrder,
                        createdAt: $now,
                        organization: $this->organization,
                    ),
                ),
            )
            ->willReturn($createdRegulationOrderRecord);

        $handler = new SaveRegulationGeneralInfoCommandHandler(
            $this->idFactory,
            $this->regulationOrderRepository,
            $this->regulationOrderRecordRepository,
            $now,
            $this->queryBus,
            $this->commandBus,
        );

        $command = new SaveRegulationGeneralInfoCommand();
        $command->identifier = 'FO2/2023';
        $command->category = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $command->title = 'Interdiction de circuler';
        $command->subject = RegulationSubjectEnum::ROAD_MAINTENANCE->value;
        $command->organization = $this->organization;

        $result = $handler($command);

        $this->assertSame($createdRegulationOrderRecord, $result);
    }

    public function testUpdate(): void
    {
        $now = new \DateTimeImmutable('2022-01-09');
        $organization = $this->createMock(Organization::class);

        $this->idFactory
            ->expects(self::never())
            ->method('make');

        $createdRegulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $createdRegulationOrderRecord
            ->expects(self::never())
            ->method('getUuid');

        $this->regulationOrderRepository
            ->expects(self::never())
            ->method('add');

        $this->regulationOrderRecordRepository
            ->expects(self::never())
            ->method('add');

        $this->queryBus
            ->expects(self::once())
            ->method('handle')
            ->with(new GetRegulationOrderTemplateQuery('92fc487a-b795-4583-88e6-0b83d23910cc'))
            ->willReturn($this->regulationOrderTemplate);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder
            ->expects(self::once())
            ->method('update')
            ->with(
                'FO2/2030',
                RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
                'Interdiction de circuler',
                RegulationSubjectEnum::ZFE->value,
                null,
                $this->regulationOrderTemplate,
                'https://www.exemple.fr/zfe',
            );

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('updateOrganization')
            ->with($organization);

        $regulationOrderHistoryCommand = new CreateRegulationOrderHistoryCommand($regulationOrder, ActionTypeEnum::UPDATE->value);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with($this->equalTo($regulationOrderHistoryCommand));
        $handler = new SaveRegulationGeneralInfoCommandHandler(
            $this->idFactory,
            $this->regulationOrderRepository,
            $this->regulationOrderRecordRepository,
            $now,
            $this->queryBus,
            $this->commandBus,
        );

        $command = new SaveRegulationGeneralInfoCommand($regulationOrderRecord);
        $command->identifier = 'FO2/2030';
        $command->organization = $organization;
        $command->category = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $command->subject = RegulationSubjectEnum::ZFE->value;
        // Nettoyé : le texte libre ne vaut que pour l'objet « Autre »
        $command->otherCategoryText = 'Trou en formation';
        $command->title = 'Interdiction de circuler';
        $command->regulationOrderTemplateUuid = '92fc487a-b795-4583-88e6-0b83d23910cc';
        $command->websiteUrl = 'https://www.exemple.fr/zfe';

        $result = $handler($command);
        $this->assertSame($regulationOrderRecord, $result);
    }

    public function testUpdateFromTemporaryToPermanentRemovesPeriodEndDates(): void
    {
        $regulationOrder = new RegulationOrder(
            uuid: 'd035fec0-30f3-4134-95b9-d74c68eb53e3',
            identifier: 'FO2/2023',
            category: RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            title: 'Interdiction de circuler',
            subject: RegulationSubjectEnum::ROAD_MAINTENANCE->value,
        );

        $period1 = $this->createMock(Period::class);
        $period1->expects(self::once())->method('removeEndDateTime');
        $period2 = $this->createMock(Period::class);
        $period2->expects(self::once())->method('removeEndDateTime');

        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::once())
            ->method('getPeriods')
            ->willReturn([$period1, $period2]);
        $regulationOrder->addMeasure($measure);

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);

        $handler = new SaveRegulationGeneralInfoCommandHandler(
            $this->idFactory,
            $this->regulationOrderRepository,
            $this->regulationOrderRecordRepository,
            new \DateTimeImmutable('2022-01-09'),
            $this->queryBus,
            $this->commandBus,
        );

        $command = new SaveRegulationGeneralInfoCommand($regulationOrderRecord);
        $command->identifier = 'FO2/2023';
        $command->organization = $this->organization;
        $command->category = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
        $command->subject = RegulationSubjectEnum::ROAD_MAINTENANCE->value;
        $command->title = 'Interdiction de circuler';

        $handler($command);

        $this->assertTrue($regulationOrder->isPermanent());
    }

    public function testUpdatePermanentKeepsPeriodsUntouched(): void
    {
        $regulationOrder = new RegulationOrder(
            uuid: 'd035fec0-30f3-4134-95b9-d74c68eb53e3',
            identifier: 'FO2/2023',
            category: RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
            title: 'Interdiction de circuler',
            subject: RegulationSubjectEnum::ROAD_MAINTENANCE->value,
        );

        // Déjà permanent, ou qui redevient temporaire : les périodes ne sont pas modifiées
        $measure = $this->createMock(Measure::class);
        $measure->expects(self::never())->method('getPeriods');
        $regulationOrder->addMeasure($measure);

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);

        $handler = new SaveRegulationGeneralInfoCommandHandler(
            $this->idFactory,
            $this->regulationOrderRepository,
            $this->regulationOrderRecordRepository,
            new \DateTimeImmutable('2022-01-09'),
            $this->queryBus,
            $this->commandBus,
        );

        foreach ([RegulationOrderCategoryEnum::PERMANENT_REGULATION, RegulationOrderCategoryEnum::TEMPORARY_REGULATION] as $category) {
            $command = new SaveRegulationGeneralInfoCommand($regulationOrderRecord);
            $command->identifier = 'FO2/2023';
            $command->organization = $this->organization;
            $command->category = $category->value;
            $command->subject = RegulationSubjectEnum::ROAD_MAINTENANCE->value;
            $command->title = 'Interdiction de circuler';

            $handler($command);
        }

        $this->assertFalse($regulationOrder->isPermanent());
    }
}
