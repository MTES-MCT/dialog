<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\Query;

use App\Application\Cifs\PolylineMakerInterface;
use App\Application\DateUtilsInterface;
use App\Application\Regulation\DTO\CifsFilterSet;
use App\Application\Regulation\NumberedRoadLabelMaker;
use App\Application\Regulation\PeriodPublicHolidaysProvider;
use App\Application\Regulation\Query\GetCifsIncidentsQuery;
use App\Application\Regulation\Query\GetCifsIncidentsQueryHandler;
use App\Application\Regulation\View\CifsIncidentView;
use App\Domain\Condition\Period\DailyRange;
use App\Domain\Condition\Period\Enum\ApplicableDayEnum;
use App\Domain\Condition\Period\Period;
use App\Domain\Condition\Period\TimeSlot;
use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\MeasureTypeEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Domain\Regulation\Location\Location;
use App\Domain\Regulation\Location\NamedStreet;
use App\Domain\Regulation\Location\NumberedRoad;
use App\Domain\Regulation\Location\RawGeoJSON;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrder;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use App\Domain\User\Organization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class GetCifsIncidentsQueryHandlerTest extends TestCase
{
    // Polyligne CIFS (« lat lon lat lon ») de la géométrie de test, stockée de A vers B
    private const POLYLINE_A_TO_B = '44.028996 1.362275 44.025665 1.35931';
    private const POLYLINE_B_TO_A = '44.025665 1.35931 44.028996 1.362275';

    private $regulationOrderRecordRepository;
    private $polylineMaker;
    private $dateUtils;
    private $translator;
    private $numberedRoadLabelMaker;
    private $publicHolidaysProvider;

    protected function setUp(): void
    {
        $this->regulationOrderRecordRepository = $this->createMock(RegulationOrderRecordRepositoryInterface::class);
        $this->polylineMaker = $this->createMock(PolylineMakerInterface::class);
        $this->dateUtils = $this->createMock(DateUtilsInterface::class);
        $this->translator = $this->createMock(TranslatorInterface::class);
        $this->numberedRoadLabelMaker = new NumberedRoadLabelMaker($this->translator);
        $this->publicHolidaysProvider = new PeriodPublicHolidaysProvider($this->dateUtils, 'Europe/Paris');
    }

    public function testGetAllEmpty(): void
    {
        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('findRegulationOrdersForCifsIncidentFormat')
            ->willReturn([]);

        $handler = new GetCifsIncidentsQueryHandler($this->regulationOrderRecordRepository, $this->polylineMaker, $this->dateUtils, $this->translator, $this->numberedRoadLabelMaker, $this->publicHolidaysProvider);
        $regulationOrders = $handler(new GetCifsIncidentsQuery());

        $this->assertEquals([], $regulationOrders);
    }

    public function testGetAll(): void
    {
        $polyline1 = '44.0289961 1.362275 44.0256652 1.359310';
        $polyline2 = '44.0256652 1.359310 44.1545432 1.34541242';
        $polyline1Merged = '44.0289961 1.362275 44.0256652 1.359310 44.1545432 1.34541242';
        $polyline1bis = '44.028906 1.3621753 44.045665 1.3533105';
        $polyline1bisDisjoint = '44.128906 1.4621753 44.145665 1.4533105';
        $polyline3 = '44.028996 1.3622753 44.025665 1.3593105';

        $geometry1 = json_encode([
            'type' => 'MultiLineString',
            'coordinates' => [
                [
                    [1.362275, 44.0289961],
                    [1.35931, 44.0256652],
                ],
                [
                    [1.35931, 44.0256652],
                    [1.34541242, 44.1545432],
                ],
            ],
        ]);

        $geometry1bis = '...geometry1bis...';

        $geometry2 = json_encode([
            'type' => 'LineString',
            'coordinates' => [
                [
                    [1.362275, 44.028996],
                    [1.35931, 44.025665],
                ],
            ],
        ]);

        $period1Id = '0661e7da-0639-7e7a-8000-153b4c23b48b';
        $period2Id = '0661e7ed-1a09-7c77-8000-17281ececeba';
        $period3Id = '0661e7ed-806d-75f0-8000-7107c838edb5';
        $period4Id = '0661e7ed-e549-7e4b-8000-945882a092c4';
        $period5Id = '066e2bff-d436-7f16-8000-57d9f6b99960';

        $uuid1 = '06716514-0a0d-7bde-8000-f23df39a6693';
        $uuid2 = '06716514-6035-7f92-8000-b1afcab7d3cf';

        $descriptionNoEntry = 'Interdiction d\'accès';
        $descriptionAlternateRoad = 'Route à alternance';

        $incident1 = new CifsIncidentView(
            id: '2024T1:02d5eb61-9ca3-4e67-aacd-726f124382d0:0',
            creationTime: new \DateTimeImmutable('2023-11-01T00:00:00+00:00'),
            type: 'ROAD_CLOSED',
            description: $descriptionNoEntry,
            street: 'Rue des Arts',
            direction: 'BOTH_DIRECTIONS',
            polyline: $polyline1Merged,
            startTime: new \DateTimeImmutable('2023-11-02T00:00:00+00:00'),
            endTime: new \DateTimeImmutable('2023-11-07T00:00:00+00:00'),
            sourceReference: '82121',
            sourceName: 'Commune de Montauban (DiaLog)',
            regulationOrderRecordUuid: $uuid1,
            schedule: [],
            subType: 'ROAD_BLOCKED_HAZARD',
        );

        // Emprise faite de deux lignes disjointes : un incident par ligne, avec le rang de la ligne en suffixe de l'ID.
        $incident1bis = new CifsIncidentView(
            id: '2024T1:066e98a9-0ce0-7e4b-8000-677c1eafc53d:0:1',
            creationTime: $incident1->creationTime,
            type: $incident1->type,
            description: $descriptionNoEntry,
            street: 'Zone Olympique',
            direction: $incident1->direction,
            polyline: $polyline1bis,
            startTime: $incident1->startTime,
            endTime: new \DateTimeImmutable('2023-11-07T00:00:00+00:00'),
            sourceReference: $incident1->sourceReference,
            sourceName: $incident1->sourceName,
            regulationOrderRecordUuid: $incident1->regulationOrderRecordUuid,
            schedule: $incident1->schedule,
            subType: $incident1->subType,
        );

        $incident1bisDisjoint = new CifsIncidentView(
            id: '2024T1:066e98a9-0ce0-7e4b-8000-677c1eafc53d:0:2',
            creationTime: $incident1bis->creationTime,
            type: $incident1bis->type,
            description: $incident1bis->description,
            street: $incident1bis->street,
            direction: $incident1bis->direction,
            polyline: $polyline1bisDisjoint,
            startTime: $incident1bis->startTime,
            endTime: $incident1bis->endTime,
            sourceReference: $incident1bis->sourceReference,
            sourceName: $incident1bis->sourceName,
            regulationOrderRecordUuid: $incident1bis->regulationOrderRecordUuid,
            schedule: $incident1bis->schedule,
            subType: $incident1bis->subType,
        );

        $incident3 = new CifsIncidentView(
            id: \sprintf('2024T2:9698b212-705c-4c46-8968-63b5a55a4d66:%s', $period1Id),
            creationTime: new \DateTimeImmutable('2023-11-01T00:00:00+00:00'),
            type: 'HAZARD',
            description: $descriptionAlternateRoad,
            street: 'Avenue de Fonneuve',
            direction: 'BOTH_DIRECTIONS',
            polyline: $polyline3,
            startTime: new \DateTimeImmutable('2023-11-02T00:00:00+00:00'),
            endTime: new \DateTimeImmutable('2023-11-06T00:00:00+00:00'),
            sourceReference: 'dialog.beta.gouv.fr',
            sourceName: 'Département de Tarn-et-Garonne (DiaLog)',
            regulationOrderRecordUuid: $uuid2,
            schedule: [
                'monday' => [
                    [
                        'startTime' => new \DateTimeImmutable('08:00'),
                        'endTime' => new \DateTimeImmutable('10:00'),
                    ],
                    [
                        'startTime' => new \DateTimeImmutable('19:00'),
                        'endTime' => new \DateTimeImmutable('21:00'),
                    ],
                ],
                'friday' => [
                    [
                        'startTime' => new \DateTimeImmutable('08:00'),
                        'endTime' => new \DateTimeImmutable('10:00'),
                    ],
                    [
                        'startTime' => new \DateTimeImmutable('19:00'),
                        'endTime' => new \DateTimeImmutable('21:00'),
                    ],
                ],
            ],
            subType: 'HAZARD_ON_ROAD_LANE_CLOSED',
        );

        $incident4 = new CifsIncidentView(
            id: \sprintf('2024T2:9698b212-705c-4c46-8968-63b5a55a4d66:%s', $period2Id),
            creationTime: $incident3->creationTime,
            type: $incident3->type,
            description: $incident3->description,
            street: $incident3->street,
            direction: $incident3->direction,
            polyline: $incident3->polyline,
            startTime: new \DateTimeImmutable('2023-11-03T00:00:00+00:00'),
            endTime: new \DateTimeImmutable('2023-11-04T23:59:00+00:00'),
            sourceReference: $incident3->sourceReference,
            sourceName: $incident3->sourceName,
            regulationOrderRecordUuid: $incident3->regulationOrderRecordUuid,
            schedule: [
                'monday' => [
                    [
                        'startTime' => new \DateTimeImmutable('03:00'),
                        'endTime' => new \DateTimeImmutable('06:00'),
                    ],
                ],
                'thursday' => [
                    [
                        'startTime' => new \DateTimeImmutable('03:00'),
                        'endTime' => new \DateTimeImmutable('06:00'),
                    ],
                ],
            ],
            subType: $incident3->subType,
        );

        $incident5 = new CifsIncidentView(
            id: \sprintf('2024T2:9698b212-705c-4c46-8968-63b5a55a4d66:%s', $period3Id),
            creationTime: $incident3->creationTime,
            type: $incident3->type,
            description: $incident3->description,
            street: $incident3->street,
            direction: $incident3->direction,
            polyline: $incident3->polyline,
            startTime: $incident4->startTime,
            endTime: $incident4->endTime,
            sourceReference: $incident3->sourceReference,
            sourceName: $incident3->sourceName,
            regulationOrderRecordUuid: $incident3->regulationOrderRecordUuid,
            schedule: [
                'sunday' => [
                    [
                        'startTime' => new \DateTimeImmutable('00:00'),
                        'endTime' => new \DateTimeImmutable('23:59'),
                    ],
                ],
            ],
            subType: $incident3->subType,
        );

        $incident6 = new CifsIncidentView(
            id: \sprintf('2024T2:9698b212-705c-4c46-8968-63b5a55a4d66:%s', $period4Id),
            creationTime: $incident3->creationTime,
            type: $incident3->type,
            description: $incident3->description,
            street: $incident3->street,
            direction: $incident3->direction,
            polyline: $incident3->polyline,
            startTime: $incident4->startTime,
            endTime: $incident4->endTime,
            sourceReference: $incident3->sourceReference,
            sourceName: $incident3->sourceName,
            regulationOrderRecordUuid: $incident3->regulationOrderRecordUuid,
            schedule: [
                'everyday' => [
                    [
                        'startTime' => new \DateTimeImmutable('14:00'),
                        'endTime' => new \DateTimeImmutable('16:00'),
                    ],
                ],
            ],
            subType: $incident3->subType,
        );

        $incident7 = new CifsIncidentView(
            id: \sprintf('2024T2:9698b212-705c-4c46-8968-63b5a55a4d66:%s', $period5Id),
            creationTime: $incident3->creationTime,
            type: $incident3->type,
            description: $incident3->description,
            street: $incident3->street,
            direction: $incident3->direction,
            polyline: $incident3->polyline,
            startTime: $incident4->startTime,
            endTime: $incident4->endTime,
            sourceReference: $incident3->sourceReference,
            sourceName: $incident3->sourceName,
            regulationOrderRecordUuid: $incident3->regulationOrderRecordUuid,
            schedule: [
                'everyday' => [
                    [
                        'startTime' => new \DateTimeImmutable('14:00'),
                        'endTime' => new \DateTimeImmutable('16:00'),
                    ],
                ],
            ],
            subType: $incident3->subType,
        );

        $regulationOrderRecord1 = $this->createMock(RegulationOrderRecord::class);

        $regulationOrderRecord1
            ->expects(self::exactly(2))
            ->method('getUuid')
            ->willReturn($uuid1);

        $regulationOrderRecord1
            ->expects(self::once())
            ->method('getCreatedAt')
            ->willReturn(new \DateTimeImmutable('2023-11-01 00:00:00'));

        $organization1 = $this->createMock(Organization::class);
        $organization1
            ->expects(self::once())
            ->method('getCode')
            ->willReturn('82121');
        $organization1
            ->expects(self::once())
            ->method('getName')
            ->willReturn('Commune de Montauban');
        $regulationOrderRecord1
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization1);

        $regulationOrder1 = $this->createMock(RegulationOrder::class);
        $regulationOrder1
            ->expects(self::once())
            ->method('getIdentifier')
            ->willReturn('2024T1');
        $regulationOrder1
            ->expects(self::once())
            ->method('getSubject')
            ->willReturn(RegulationSubjectEnum::INCIDENT->value);

        $measure1 = $this->createMock(Measure::class);
        $measure1
            ->expects(self::atLeastOnce())
            ->method('getType')
            ->willReturn(MeasureTypeEnum::NO_ENTRY->value);

        $measure1
            ->expects(self::once())
            ->method('getPeriods')
            ->willReturn([]);

        $this->dateUtils
            ->expects(self::once())
            ->method('addDays')
            ->with(new \DateTimeImmutable('2023-11-06 00:00:00'), 1)
            ->willReturn(new \DateTimeImmutable('2023-11-07 00:00:00'));

        $this->dateUtils
            ->method('getNow')
            ->willReturn(new \DateTimeImmutable('2023-11-01 00:00:00'));

        $this->translator
            ->expects(self::exactly(8))
            ->method('trans')
            ->with(self::logicalOr(
                self::equalTo('regulation.measure.type.noEntry'),
                self::equalTo('regulation.measure.type.alternateRoad'),
            ))
            ->willReturnCallback(fn (string $id) => $id === 'regulation.measure.type.noEntry' ? $descriptionNoEntry : $descriptionAlternateRoad);

        $location1 = $this->createMock(Location::class);
        $location1
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('02d5eb61-9ca3-4e67-aacd-726f124382d0');
        $location1
            ->expects(self::once())
            ->method('getCifsStreetLabel')
            ->willReturn('Rue des Arts');
        $location1
            ->expects(self::once())
            ->method('getGeometry')
            ->willReturn($geometry1);

        $location1bis = $this->createMock(Location::class);
        $rawGeoJSON = $this->createMock(RawGeoJSON::class);
        $location1bis
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('066e98a9-0ce0-7e4b-8000-677c1eafc53d');
        $location1bis
            ->expects(self::once())
            ->method('getCifsStreetLabel')
            ->willReturn('Zone Olympique');
        $location1bis
            ->expects(self::once())
            ->method('getRawGeoJSON')
            ->willReturn($rawGeoJSON);
        $location1bis
            ->expects(self::once())
            ->method('getGeometry')
            ->willReturn($geometry1bis);
        $matcher = self::exactly(3);

        $this->polylineMaker
            ->expects($matcher)
            ->method('normalizeToLineStringGeoJSON')->willReturnCallback(function (...$parameters) use ($matcher, $geometry1, $geometry1bis, $geometry2) {
                if ($matcher->numberOfInvocations() === 1) {
                    $this->assertEquals($geometry1, $parameters[0]);

                    return $geometry1;
                }
                if ($matcher->numberOfInvocations() === 2) {
                    $this->assertEquals($geometry1bis, $parameters[0]);

                    return $geometry1bis;
                }
                if ($matcher->numberOfInvocations() === 3) {
                    $this->assertEquals($geometry2, $parameters[0]);

                    return $geometry2;
                }
            });

        $this->polylineMaker
            ->expects(self::once())
            ->method('attemptMergeLines')
            ->with($geometry1bis)
            ->willReturn('mergedGeometry1bis');

        $measure1
            ->expects(self::once())
            ->method('getLocations')
            ->willReturn([$location1, $location1bis]);

        $regulationOrder1
            ->expects(self::once())
            ->method('getMeasures')
            ->willReturn([$measure1]);

        $regulationOrderRecord1
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder1);

        $regulationOrderRecord2 = $this->createMock(RegulationOrderRecord::class);

        $regulationOrderRecord2
            ->expects(self::exactly(2))
            ->method('getUuid')
            ->willReturn($uuid2);

        $regulationOrderRecord2
            ->expects(self::once())
            ->method('getCreatedAt')
            ->willReturn(new \DateTimeImmutable('2023-11-01 00:00:00'));

        // Organisation sans code : on retombe sur la référence de DiaLog
        $organization2 = $this->createMock(Organization::class);
        $organization2
            ->expects(self::once())
            ->method('getCode')
            ->willReturn(null);
        $organization2
            ->expects(self::once())
            ->method('getName')
            ->willReturn('Département de Tarn-et-Garonne');
        $regulationOrderRecord2
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization2);

        $regulationOrder2 = $this->createMock(RegulationOrder::class);
        $regulationOrder2
            ->expects(self::once())
            ->method('getIdentifier')
            ->willReturn('2024T2');

        $regulationOrder2
            ->expects(self::once())
            ->method('getSubject')
            ->willReturn(RegulationSubjectEnum::ROAD_MAINTENANCE->value);

        $measure2 = $this->createMock(Measure::class);
        $measure2
            ->expects(self::atLeastOnce())
            ->method('getType')
            ->willReturn(MeasureTypeEnum::ALTERNATE_ROAD->value);

        $period1 = $this->createMock(Period::class);
        $period1
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn($period1Id);
        $period1
            ->expects(self::once())
            ->method('getStartDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-02 00:00:00'));
        $period1
            ->expects(self::once())
            ->method('getEndDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-06 00:00:00'));

        $dailyRange1 = $this->createMock(DailyRange::class);
        $dailyRange1
            ->expects(self::once())
            ->method('getApplicableDays')
            ->willReturn([ApplicableDayEnum::MONDAY->value, ApplicableDayEnum::FRIDAY->value]);
        $period1
            ->expects(self::once())
            ->method('getDailyRange')
            ->willReturn($dailyRange1);

        $timeSlot1 = $this->createMock(TimeSlot::class);
        $timeSlot1
            ->expects(self::once())
            ->method('getStartTime')
            ->willReturn(new \DateTimeImmutable('08:00'));
        $timeSlot1
            ->expects(self::once())
            ->method('getEndTime')
            ->willReturn(new \DateTimeImmutable('10:00'));

        $timeSlot2 = $this->createMock(TimeSlot::class);
        $timeSlot2
            ->expects(self::once())
            ->method('getStartTime')
            ->willReturn(new \DateTimeImmutable('19:00'));
        $timeSlot2
            ->expects(self::once())
            ->method('getEndTime')
            ->willReturn(new \DateTimeImmutable('21:00'));

        $period1
            ->expects(self::once())
            ->method('getTimeSlots')
            ->willReturn([$timeSlot1, $timeSlot2]);

        $period2 = $this->createMock(Period::class);
        $period2
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn($period2Id);
        $period2
            ->expects(self::once())
            ->method('getStartDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-03 00:00:00'));
        $period2
            ->expects(self::once())
            ->method('getEndDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-04 23:59:00'));

        $dailyRange2 = $this->createMock(DailyRange::class);
        $dailyRange2
            ->expects(self::once())
            ->method('getApplicableDays')
            ->willReturn([ApplicableDayEnum::MONDAY->value, ApplicableDayEnum::THURSDAY->value]);
        $period2
            ->expects(self::once())
            ->method('getDailyRange')
            ->willReturn($dailyRange2);

        $timeSlot3 = $this->createMock(TimeSlot::class);
        $timeSlot3
            ->expects(self::once())
            ->method('getStartTime')
            ->willReturn(new \DateTimeImmutable('03:00'));
        $timeSlot3
            ->expects(self::once())
            ->method('getEndTime')
            ->willReturn(new \DateTimeImmutable('06:00'));

        $period2
            ->expects(self::once())
            ->method('getTimeSlots')
            ->willReturn([$timeSlot3]);

        $period3 = $this->createMock(Period::class);
        $period3
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn($period3Id);
        $period3
            ->expects(self::once())
            ->method('getStartDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-03 00:00:00'));
        $period3
            ->expects(self::once())
            ->method('getEndDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-04 23:59:00'));

        $dailyRange3 = $this->createMock(DailyRange::class);
        $dailyRange3
            ->expects(self::once())
            ->method('getApplicableDays')
            ->willReturn([ApplicableDayEnum::SUNDAY->value]);
        $period3
            ->expects(self::once())
            ->method('getDailyRange')
            ->willReturn($dailyRange3);
        $period3
            ->expects(self::once())
            ->method('getTimeSlots')
            ->willReturn([]); // Whole day

        // Daily range with all days
        $period4 = $this->createMock(Period::class);
        $period4
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn($period4Id);
        $period4
            ->expects(self::once())
            ->method('getStartDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-03 00:00:00'));
        $period4
            ->expects(self::once())
            ->method('getEndDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-04 23:59:00'));

        $dailyRange4 = $this->createMock(DailyRange::class);
        $dailyRange4
            ->expects(self::once())
            ->method('getApplicableDays')
            ->willReturn([
                ApplicableDayEnum::MONDAY->value,
                ApplicableDayEnum::TUESDAY->value,
                ApplicableDayEnum::WEDNESDAY->value,
                ApplicableDayEnum::THURSDAY->value,
                ApplicableDayEnum::FRIDAY->value,
                ApplicableDayEnum::SATURDAY->value,
                ApplicableDayEnum::SUNDAY->value,
            ]);
        $period4
            ->expects(self::once())
            ->method('getDailyRange')
            ->willReturn($dailyRange4);

        $timeSlot4 = $this->createMock(TimeSlot::class);
        $timeSlot4
            ->expects(self::once())
            ->method('getStartTime')
            ->willReturn(new \DateTimeImmutable('14:00'));
        $timeSlot4
            ->expects(self::once())
            ->method('getEndTime')
            ->willReturn(new \DateTimeImmutable('16:00'));
        $period4
            ->expects(self::once())
            ->method('getTimeSlots')
            ->willReturn([$timeSlot4]);

        // Time slots without daily range
        $period5 = $this->createMock(Period::class);
        $period5
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn($period5Id);
        $period5
            ->expects(self::once())
            ->method('getStartDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-03 00:00:00'));
        $period5
            ->expects(self::once())
            ->method('getEndDateTime')
            ->willReturn(new \DateTimeImmutable('2023-11-04 23:59:00'));
        $period5
            ->expects(self::once())
            ->method('getDailyRange')
            ->willReturn(null);

        $timeSlot5 = $this->createMock(TimeSlot::class);
        $timeSlot5
            ->expects(self::once())
            ->method('getStartTime')
            ->willReturn(new \DateTimeImmutable('14:00'));
        $timeSlot5
            ->expects(self::once())
            ->method('getEndTime')
            ->willReturn(new \DateTimeImmutable('16:00'));
        $period5
            ->expects(self::once())
            ->method('getTimeSlots')
            ->willReturn([$timeSlot5]);

        $measure2
            ->expects(self::once())
            ->method('getPeriods')
            ->willReturn([$period1, $period2, $period3, $period4, $period5]);

        $location2 = $this->createMock(Location::class);
        $location2
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('9698b212-705c-4c46-8968-63b5a55a4d66');
        $location2
            ->expects(self::once())
            ->method('getCifsStreetLabel')
            ->willReturn('Avenue de Fonneuve');
        $location2
            ->expects(self::once())
            ->method('getGeometry')
            ->willReturn($geometry2);

        $measure2
            ->expects(self::once())
            ->method('getLocations')
            ->willReturn([$location2]);

        $regulationOrder2
            ->expects(self::once())
            ->method('getMeasures')
            ->willReturn([$measure2]);

        $regulationOrderRecord2
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder2);
        $matcher = self::exactly(3);

        $this->polylineMaker
            ->expects($matcher)
            ->method('getPolylines')->willReturnCallback(function (...$parameters) use ($matcher, $geometry1, $geometry2, $polyline1Merged, $polyline1bis, $polyline1bisDisjoint, $polyline3) {
                // Emprises en double sens : pas de mode orienté
                $this->assertFalse($parameters[1]);

                if ($matcher->numberOfInvocations() === 1) {
                    $this->assertEquals($geometry1, $parameters[0]);

                    return [$polyline1Merged];
                }
                if ($matcher->numberOfInvocations() === 2) {
                    $this->assertEquals('mergedGeometry1bis', $parameters[0]);

                    return [$polyline1bis, $polyline1bisDisjoint];
                }
                if ($matcher->numberOfInvocations() === 3) {
                    $this->assertEquals($geometry2, $parameters[0]);

                    return [$polyline3];
                }
            });

        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('findRegulationOrdersForCifsIncidentFormat')
            ->willReturn([$regulationOrderRecord1, $regulationOrderRecord2]);

        $startDate1 = new \DateTimeImmutable('2023-11-02 00:00:00');
        $endDate1 = new \DateTimeImmutable('2023-11-06 00:00:00');
        $startDate2 = new \DateTimeImmutable('2023-11-02 00:00:00');
        $endDate2 = new \DateTimeImmutable('2023-11-06 00:00:00');

        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('getOverallDatesByRegulationUuids')
            ->with([$uuid1, $uuid2])
            ->willReturn([
                $uuid1 => ['uuid' => $uuid1, 'overallStartDate' => $startDate1, 'overallEndDate' => $endDate1],
                $uuid2 => ['uuid' => $uuid2, 'overallStartDate' => $startDate2, 'overallEndDate' => $endDate2],
            ]);

        $handler = new GetCifsIncidentsQueryHandler($this->regulationOrderRecordRepository, $this->polylineMaker, $this->dateUtils, $this->translator, $this->numberedRoadLabelMaker, $this->publicHolidaysProvider);
        $incidents = $handler(new GetCifsIncidentsQuery());
        $this->assertEquals(
            [$incident1, $incident1bis, $incident1bisDisjoint, $incident3, $incident4, $incident5, $incident6, $incident7],
            $incidents,
        );
    }

    public function testGetAllReversesPolylineForBToANamedStreet(): void
    {
        $namedStreet = $this->createMock(NamedStreet::class);
        $namedStreet
            ->expects(self::once())
            ->method('getDirection')
            ->willReturn(DirectionEnum::B_TO_A->value);

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::once())
            ->method('getCifsStreetLabel')
            ->willReturn('Rue des Arts');
        $location
            ->expects(self::once())
            ->method('getNamedStreet')
            ->willReturn($namedStreet);

        // La géométrie est stockée de A vers B : la polyligne est retournée pour une restriction de B vers A
        $this->assertOneDirectionIncident($location, 'Rue des Arts', MeasureTypeEnum::NO_ENTRY, self::POLYLINE_B_TO_A);
    }

    public function testGetAllReversesPolylineForBToANumberedRoad(): void
    {
        $numberedRoad = $this->createMock(NumberedRoad::class);
        $numberedRoad
            ->expects(self::once())
            ->method('getDirection')
            ->willReturn(DirectionEnum::B_TO_A->value);
        $numberedRoad->method('getRoadNumber')->willReturn('D110');
        $numberedRoad->method('getAdministrator')->willReturn('Ardèche');
        $numberedRoad->method('getFromPointNumber')->willReturn('1');
        $numberedRoad->method('getToPointNumber')->willReturn('5');

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::never())
            ->method('getCifsStreetLabel');
        $location
            ->expects(self::once())
            ->method('getNumberedRoad')
            ->willReturn($numberedRoad);

        // Le libellé des PR passe par le traducteur, qui renvoie ici la clé telle quelle
        $this->assertOneDirectionIncident($location, 'D110 (Ardèche) regulation.location.reference_point', MeasureTypeEnum::NO_ENTRY, self::POLYLINE_B_TO_A);
    }

    #[DataProvider('provideOneWayDirections')]
    public function testGetAllClosesOppositeDirectionForOneWay(string $allowedDirection, string $expectedPolyline): void
    {
        $namedStreet = $this->createMock(NamedStreet::class);
        $namedStreet
            ->expects(self::once())
            ->method('getDirection')
            ->willReturn($allowedDirection);

        $location = $this->createMock(Location::class);
        $location
            ->expects(self::once())
            ->method('getCifsStreetLabel')
            ->willReturn('Rue des Arts');
        $location
            ->expects(self::once())
            ->method('getNamedStreet')
            ->willReturn($namedStreet);

        $this->assertOneDirectionIncident($location, 'Rue des Arts', MeasureTypeEnum::ONE_WAY, $expectedPolyline);
    }

    public static function provideOneWayDirections(): array
    {
        return [
            // Le sens saisi est le sens autorisé : l'incident ferme le sens opposé
            'circulation autorisée de A vers B' => [DirectionEnum::A_TO_B->value, self::POLYLINE_B_TO_A],
            'circulation autorisée de B vers A' => [DirectionEnum::B_TO_A->value, self::POLYLINE_A_TO_B],
        ];
    }

    #[DataProvider('provideDirectionsWithoutSingleWay')]
    public function testGetAllSkipsOneWayWithoutSingleDirection(?string $direction): void
    {
        $uuid = '06716514-0a0d-7bde-8000-f23df39a6693';
        $geometry = '{"type":"LineString","coordinates":[[1.362275,44.028996],[1.35931,44.025665]]}';

        $namedStreet = null;

        if ($direction !== null) {
            $namedStreet = $this->createMock(NamedStreet::class);
            $namedStreet->method('getDirection')->willReturn($direction);
        }

        $location = $this->createMock(Location::class);
        $location->method('getUuid')->willReturn('02d5eb61-9ca3-4e67-aacd-726f124382d0');
        $location->method('getCifsStreetLabel')->willReturn('Rue des Arts');
        $location->method('getNamedStreet')->willReturn($namedStreet);
        $location->method('getGeometry')->willReturn($geometry);

        $measure = $this->createMock(Measure::class);
        $measure->method('getType')->willReturn(MeasureTypeEnum::ONE_WAY->value);
        $measure->method('getPeriods')->willReturn([]);
        $measure->method('getLocations')->willReturn([$location]);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder->method('getIdentifier')->willReturn('2024T3');
        $regulationOrder->method('getMeasures')->willReturn([$measure]);

        $organization = $this->createMock(Organization::class);
        $organization->method('getCode')->willReturn('82121');
        $organization->method('getName')->willReturn('Commune de Montauban');

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord->method('getUuid')->willReturn($uuid);
        $regulationOrderRecord->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2023-11-01 00:00:00'));
        $regulationOrderRecord->method('getOrganization')->willReturn($organization);
        $regulationOrderRecord->method('getRegulationOrder')->willReturn($regulationOrder);

        $this->dateUtils->method('addDays')->willReturn(new \DateTimeImmutable('2023-11-07 00:00:00'));
        $this->polylineMaker->method('normalizeToLineStringGeoJSON')->willReturn($geometry);
        // Rien à fermer : l'emprise est écartée avant le calcul de la polyligne
        $this->polylineMaker->expects(self::never())->method('getPolylines');
        $this->regulationOrderRecordRepository->method('findRegulationOrdersForCifsIncidentFormat')->willReturn([$regulationOrderRecord]);
        $this->regulationOrderRecordRepository->method('getOverallDatesByRegulationUuids')->willReturn([
            $uuid => [
                'overallStartDate' => new \DateTimeImmutable('2023-11-02 00:00:00'),
                'overallEndDate' => new \DateTimeImmutable('2023-11-06 00:00:00'),
            ],
        ]);

        $handler = new GetCifsIncidentsQueryHandler($this->regulationOrderRecordRepository, $this->polylineMaker, $this->dateUtils, $this->translator, $this->numberedRoadLabelMaker, $this->publicHolidaysProvider);

        $this->assertSame([], $handler(new GetCifsIncidentsQuery()));
    }

    public static function provideDirectionsWithoutSingleWay(): array
    {
        return [
            'double sens (ville entière, donnée antérieure à la règle de saisie)' => [DirectionEnum::BOTH->value],
            'emprise sans sens (zone)' => [null],
        ];
    }

    /**
     * Vérifie l'incident ONE_DIRECTION produit pour une emprise à sens unique, dont la géométrie
     * est stockée de A vers B : seul l'ordre des points de la polyligne dit quel sens est fermé.
     */
    private function assertOneDirectionIncident(Location $location, string $expectedStreet, MeasureTypeEnum $measureType, string $expectedPolyline): void
    {
        $geometry = '{"type":"LineString","coordinates":[[1.362275,44.028996],[1.35931,44.025665]]}';
        $polyline = self::POLYLINE_A_TO_B;
        $descriptions = [
            'regulation.measure.type.noEntry' => 'Interdiction d\'accès',
            'regulation.measure.type.oneWay' => 'Sens unique',
        ];
        $uuid = '06716514-0a0d-7bde-8000-f23df39a6693';

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord
            ->expects(self::exactly(2))
            ->method('getUuid')
            ->willReturn($uuid);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getCreatedAt')
            ->willReturn(new \DateTimeImmutable('2023-11-01 00:00:00'));

        $organization = $this->createMock(Organization::class);
        $organization
            ->expects(self::once())
            ->method('getCode')
            ->willReturn('82121');
        $organization
            ->expects(self::once())
            ->method('getName')
            ->willReturn('Commune de Montauban');
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getOrganization')
            ->willReturn($organization);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder
            ->expects(self::once())
            ->method('getIdentifier')
            ->willReturn('2024T3');
        $regulationOrder
            ->expects(self::once())
            ->method('getSubject')
            ->willReturn(RegulationSubjectEnum::ROAD_MAINTENANCE->value);

        $location
            ->expects(self::once())
            ->method('getUuid')
            ->willReturn('02d5eb61-9ca3-4e67-aacd-726f124382d0');
        $location
            ->expects(self::once())
            ->method('getGeometry')
            ->willReturn($geometry);

        $measure = $this->createMock(Measure::class);
        $measure
            ->expects(self::atLeastOnce())
            ->method('getType')
            ->willReturn($measureType->value);
        $measure
            ->expects(self::once())
            ->method('getPeriods')
            ->willReturn([]);
        $measure
            ->expects(self::once())
            ->method('getLocations')
            ->willReturn([$location]);

        $regulationOrder
            ->expects(self::once())
            ->method('getMeasures')
            ->willReturn([$measure]);
        $regulationOrderRecord
            ->expects(self::once())
            ->method('getRegulationOrder')
            ->willReturn($regulationOrder);

        $this->polylineMaker
            ->expects(self::once())
            ->method('normalizeToLineStringGeoJSON')
            ->with($geometry)
            ->willReturn($geometry);
        $this->polylineMaker
            ->expects(self::once())
            ->method('getPolylines')
            // Sens unique : mode orienté, aucun tronçon ne doit être parcouru à rebours
            ->with($geometry, true)
            ->willReturn([$polyline]);

        $this->dateUtils
            ->expects(self::once())
            ->method('addDays')
            ->with(new \DateTimeImmutable('2023-11-06 00:00:00'), 1)
            ->willReturn(new \DateTimeImmutable('2023-11-07 00:00:00'));

        $this->translator
            ->expects(self::atLeastOnce())
            ->method('trans')
            ->willReturnCallback(fn (string $id) => $descriptions[$id] ?? $id);

        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('findRegulationOrdersForCifsIncidentFormat')
            ->willReturn([$regulationOrderRecord]);
        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('getOverallDatesByRegulationUuids')
            ->with([$uuid])
            ->willReturn([
                $uuid => [
                    'uuid' => $uuid,
                    'overallStartDate' => new \DateTimeImmutable('2023-11-02 00:00:00'),
                    'overallEndDate' => new \DateTimeImmutable('2023-11-06 00:00:00'),
                ],
            ]);

        $handler = new GetCifsIncidentsQueryHandler($this->regulationOrderRecordRepository, $this->polylineMaker, $this->dateUtils, $this->translator, $this->numberedRoadLabelMaker, $this->publicHolidaysProvider);
        $incidents = $handler(new GetCifsIncidentsQuery());

        $this->assertEquals(
            [
                new CifsIncidentView(
                    id: '2024T3:02d5eb61-9ca3-4e67-aacd-726f124382d0:0',
                    creationTime: new \DateTimeImmutable('2023-11-01T00:00:00+00:00'),
                    type: 'ROAD_CLOSED',
                    description: $descriptions['regulation.measure.type.' . $measureType->value],
                    street: $expectedStreet,
                    direction: 'ONE_DIRECTION',
                    polyline: $expectedPolyline,
                    startTime: new \DateTimeImmutable('2023-11-02T00:00:00+00:00'),
                    endTime: new \DateTimeImmutable('2023-11-07T00:00:00+00:00'),
                    sourceReference: '82121',
                    sourceName: 'Commune de Montauban (DiaLog)',
                    regulationOrderRecordUuid: $uuid,
                    schedule: [],
                    subType: 'ROAD_BLOCKED_CONSTRUCTION',
                ),
            ],
            $incidents,
        );
    }

    public function testFilters(): void
    {
        $this->regulationOrderRecordRepository
            ->expects(self::once())
            ->method('findRegulationOrdersForCifsIncidentFormat')
            ->with(['my_source'], ['identifier1'], ['591b83d1-c70d-4b18-85be-091acd73b087'], ['1f368233-b63b-4ca9-a021-83ba997499d1'])
            ->willReturn([]); // Don't care, we just test that the filters were passed to the repository method

        $handler = new GetCifsIncidentsQueryHandler(
            $this->regulationOrderRecordRepository,
            $this->polylineMaker,
            $this->dateUtils,
            $this->translator,
            $this->numberedRoadLabelMaker,
            $this->publicHolidaysProvider,
            new CifsFilterSet(
                allowedSources: ['my_source'],
                excludedIdentifiers: ['identifier1'],
                allowedLocationIds: ['591b83d1-c70d-4b18-85be-091acd73b087'],
                excludedOrgUuids: ['1f368233-b63b-4ca9-a021-83ba997499d1'],
            ),
        );
        $incidents = $handler(new GetCifsIncidentsQuery());

        $this->assertEquals([], $incidents);
    }

    public function testSplitsIncidentAroundPublicHolidays(): void
    {
        $tz = new \DateTimeZone('Europe/Paris');
        $periodId = '0661e7da-0639-7e7a-8000-153b4c23b48b';
        $uuid = '06716514-0a0d-7bde-8000-f23df39a6693';

        $this->dateUtils->method('getNow')->willReturn(new \DateTimeImmutable('2026-10-29 10:00:00', $tz));
        $this->translator->method('trans')->willReturn('Interdiction d\'accès');

        $organization = $this->createMock(Organization::class);
        $organization->method('getCode')->willReturn('82121');
        $organization->method('getName')->willReturn('Commune de Montauban');
        $organization->method('getDepartmentCode')->willReturn('82');

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord->method('getUuid')->willReturn($uuid);
        $regulationOrderRecord->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2026-10-01 00:00:00'));
        $regulationOrderRecord->method('getOrganization')->willReturn($organization);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder->method('getIdentifier')->willReturn('2026T1');
        $regulationOrder->method('getRegulationOrderRecord')->willReturn($regulationOrderRecord);
        $regulationOrderRecord->method('getRegulationOrder')->willReturn($regulationOrder);

        $measure = $this->createMock(Measure::class);
        $measure->method('getType')->willReturn(MeasureTypeEnum::NO_ENTRY->value);
        $measure->method('getRegulationOrder')->willReturn($regulationOrder);
        $regulationOrder->method('getMeasures')->willReturn([$measure]);

        $period = $this->createMock(Period::class);
        $period->method('getUuid')->willReturn($periodId);
        $period->method('getMeasure')->willReturn($measure);
        $period->method('isPublicHolidaysExcluded')->willReturn(true);
        $period->method('getStartDateTime')->willReturn(new \DateTimeImmutable('2026-10-26 00:00:00', $tz));
        $period->method('getEndDateTime')->willReturn(new \DateTimeImmutable('2026-11-15 00:00:00', $tz));
        $period->method('getTimeSlots')->willReturn([]);
        $measure->method('getPeriods')->willReturn([$period]);

        $location = $this->createMock(Location::class);
        $location->method('getUuid')->willReturn('location-uuid');
        $location->method('getCifsStreetLabel')->willReturn('Rue des Arts');
        $location->method('getGeometry')->willReturn('geometry');
        $measure->method('getLocations')->willReturn([$location]);

        $this->polylineMaker->method('normalizeToLineStringGeoJSON')->willReturn('geometry');
        $this->polylineMaker->method('getPolylines')->willReturn(['polyline']);
        $this->regulationOrderRecordRepository->method('findRegulationOrdersForCifsIncidentFormat')->willReturn([$regulationOrderRecord]);
        $this->regulationOrderRecordRepository->method('getOverallDatesByRegulationUuids')->willReturn([
            $uuid => ['overallStartDate' => null, 'overallEndDate' => null],
        ]);

        $handler = new GetCifsIncidentsQueryHandler($this->regulationOrderRecordRepository, $this->polylineMaker, $this->dateUtils, $this->translator, $this->numberedRoadLabelMaker, $this->publicHolidaysProvider);
        $incidents = $handler(new GetCifsIncidentsQuery());

        // November 1st and 11th are excluded
        $this->assertSame(
            [
                ['2026T1:location-uuid:' . $periodId, '2026-10-26T00:00:00+01:00', '2026-11-01T00:00:00+01:00'],
                ['2026T1:location-uuid:' . $periodId . ':20261102', '2026-11-02T00:00:00+01:00', '2026-11-11T00:00:00+01:00'],
                ['2026T1:location-uuid:' . $periodId . ':20261112', '2026-11-12T00:00:00+01:00', '2026-11-15T00:00:00+01:00'],
            ],
            array_map(
                fn (CifsIncidentView $incident) => [
                    $incident->id,
                    $incident->startTime->format(\DateTimeInterface::ATOM),
                    $incident->endTime->format(\DateTimeInterface::ATOM),
                ],
                $incidents,
            ),
        );
    }

    public function testKeepsStableIdentifiersAfterPublicHolidayPasses(): void
    {
        $tz = new \DateTimeZone('Europe/Paris');
        $periodId = '0661e7da-0639-7e7a-8000-153b4c23b48b';
        $uuid = '06716514-0a0d-7bde-8000-f23df39a6693';

        // Consultation APRÈS le 1er novembre : le segment actif doit garder le même identifiant
        // (period-uuid:20261102) que lors d'une consultation antérieure, et le premier segment
        // expiré ne doit plus être publié.
        $this->dateUtils->method('getNow')->willReturn(new \DateTimeImmutable('2026-11-02 10:00:00', $tz));
        $this->translator->method('trans')->willReturn('Interdiction d\'accès');

        $organization = $this->createMock(Organization::class);
        $organization->method('getCode')->willReturn('82121');
        $organization->method('getName')->willReturn('Commune de Montauban');
        $organization->method('getDepartmentCode')->willReturn('82');

        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $regulationOrderRecord->method('getUuid')->willReturn($uuid);
        $regulationOrderRecord->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2026-10-01 00:00:00'));
        $regulationOrderRecord->method('getOrganization')->willReturn($organization);

        $regulationOrder = $this->createMock(RegulationOrder::class);
        $regulationOrder->method('getIdentifier')->willReturn('2026T1');
        $regulationOrder->method('getRegulationOrderRecord')->willReturn($regulationOrderRecord);
        $regulationOrderRecord->method('getRegulationOrder')->willReturn($regulationOrder);

        $measure = $this->createMock(Measure::class);
        $measure->method('getType')->willReturn(MeasureTypeEnum::NO_ENTRY->value);
        $measure->method('getRegulationOrder')->willReturn($regulationOrder);
        $regulationOrder->method('getMeasures')->willReturn([$measure]);

        $period = $this->createMock(Period::class);
        $period->method('getUuid')->willReturn($periodId);
        $period->method('getMeasure')->willReturn($measure);
        $period->method('isPublicHolidaysExcluded')->willReturn(true);
        $period->method('getStartDateTime')->willReturn(new \DateTimeImmutable('2026-10-26 00:00:00', $tz));
        $period->method('getEndDateTime')->willReturn(new \DateTimeImmutable('2026-11-15 00:00:00', $tz));
        $period->method('getTimeSlots')->willReturn([]);
        $measure->method('getPeriods')->willReturn([$period]);

        $location = $this->createMock(Location::class);
        $location->method('getUuid')->willReturn('location-uuid');
        $location->method('getCifsStreetLabel')->willReturn('Rue des Arts');
        $location->method('getGeometry')->willReturn('geometry');
        $measure->method('getLocations')->willReturn([$location]);

        $this->polylineMaker->method('normalizeToLineStringGeoJSON')->willReturn('geometry');
        $this->polylineMaker->method('getPolylines')->willReturn(['polyline']);
        $this->regulationOrderRecordRepository->method('findRegulationOrdersForCifsIncidentFormat')->willReturn([$regulationOrderRecord]);
        $this->regulationOrderRecordRepository->method('getOverallDatesByRegulationUuids')->willReturn([
            $uuid => ['overallStartDate' => null, 'overallEndDate' => null],
        ]);

        $handler = new GetCifsIncidentsQueryHandler($this->regulationOrderRecordRepository, $this->polylineMaker, $this->dateUtils, $this->translator, $this->numberedRoadLabelMaker, $this->publicHolidaysProvider);
        $incidents = $handler(new GetCifsIncidentsQuery());

        // Le premier segment (avant le 1er novembre) est expiré : il n'est plus publié.
        // Le segment actif conserve l'identifiant stable ':20261102'.
        $this->assertSame(
            [
                ['2026T1:location-uuid:' . $periodId . ':20261102', '2026-11-02T00:00:00+01:00', '2026-11-11T00:00:00+01:00'],
                ['2026T1:location-uuid:' . $periodId . ':20261112', '2026-11-12T00:00:00+01:00', '2026-11-15T00:00:00+01:00'],
            ],
            array_map(
                fn (CifsIncidentView $incident) => [
                    $incident->id,
                    $incident->startTime->format(\DateTimeInterface::ATOM),
                    $incident->endTime->format(\DateTimeInterface::ATOM),
                ],
                $incidents,
            ),
        );
    }
}
