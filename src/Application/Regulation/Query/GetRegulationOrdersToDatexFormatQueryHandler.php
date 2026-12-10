<?php

declare(strict_types=1);

namespace App\Application\Regulation\Query;

use App\Application\Regulation\NumberedRoadLabelMaker;
use App\Application\Regulation\View\DatexLocationView;
use App\Application\Regulation\View\DatexTrafficRegulationView;
use App\Application\Regulation\View\DatexValidityConditionView;
use App\Application\Regulation\View\DatexVehicleConditionView;
use App\Application\Regulation\View\RegulationOrderDatexListItemView;
use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use App\Domain\Regulation\Location\Location;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;

final class GetRegulationOrdersToDatexFormatQueryHandler
{
    public function __construct(
        private RegulationOrderRecordRepositoryInterface $repository,
        private NumberedRoadLabelMaker $numberedRoadLabelMaker,
    ) {
    }

    public function __invoke(GetRegulationOrdersToDatexFormatQuery $query): iterable
    {
        $uuids = $this->repository->findUuidsForDatexFormat(
            includePermanent: $query->includePermanent,
            includeTemporary: $query->includeTemporary,
            includeExpired: $query->includeExpired,
        );

        if ($uuids === []) {
            return;
        }

        $overallDates = $this->repository->getOverallDatesByRegulationUuids($uuids);

        /** @var RegulationOrderRecord $regulationOrderRecord */
        foreach ($this->repository->iterateRegulationOrdersForDatexFormatByUuids($uuids) as $regulationOrderRecord) {
            $uuid = $regulationOrderRecord->getUuid();
            $regulationOrder = $regulationOrderRecord->getRegulationOrder();

            $trafficRegulations = [];

            /** @var Measure $measure */
            foreach ($regulationOrder->getMeasures() as $measure) {
                $measureType = $measure->getType();
                $maxSpeed = $measure->getMaxSpeed();
                $vehicleSet = $measure->getVehicleSet();

                $vehicleConditions = [];

                if ($vehicleSet) {
                    foreach ($vehicleSet->getRestrictedTypes() as $restrictedVehicleType) {
                        if (VehicleTypeEnum::CRITAIR->value === $restrictedVehicleType) {
                            foreach ($vehicleSet->getCritairTypes() as $restrictedCritairTypes) {
                                $vehicleConditions[] = new DatexVehicleConditionView($restrictedCritairTypes);
                            }
                        } elseif (VehicleTypeEnum::DIMENSIONS->value === $restrictedVehicleType) {
                            $vehicleConditions[] = new DatexVehicleConditionView(
                                vehicleType: $restrictedVehicleType,
                                maxWidth: $vehicleSet->getMaxWidth(),
                                maxLength: $vehicleSet->getMaxLength(),
                                maxHeight: $vehicleSet->getMaxHeight(),
                            );
                        } elseif (VehicleTypeEnum::HEAVY_GOODS_VEHICLE->value === $restrictedVehicleType) {
                            $vehicleConditions[] = new DatexVehicleConditionView(
                                vehicleType: $restrictedVehicleType,
                                maxWeight: $vehicleSet->getHeavyweightMaxWeight(),
                            );
                        } elseif (VehicleTypeEnum::OTHER->value === $restrictedVehicleType) {
                            $vehicleConditions[] = new DatexVehicleConditionView(
                                vehicleType: $restrictedVehicleType,
                                otherTypeText: $vehicleSet->getOtherRestrictedTypeText(),
                            );
                        } else {
                            $vehicleConditions[] = new DatexVehicleConditionView(
                                vehicleType: $restrictedVehicleType,
                            );
                        }
                    }

                    foreach ($vehicleSet->getExemptedTypes() as $exemptedVehicleType) {
                        if (VehicleTypeEnum::OTHER->value === $exemptedVehicleType) {
                            $vehicleConditions[] = new DatexVehicleConditionView(
                                vehicleType: $exemptedVehicleType,
                                otherTypeText: $vehicleSet->getOtherExemptedTypeText(),
                                isExempted: true,
                            );
                        } else {
                            $exemptedVehicleCondition = new DatexVehicleConditionView($exemptedVehicleType, isExempted: true);

                            // Plusieurs types DiaLog peuvent donner la même condition DATEX (ex. police et véhicules
                            // d'urgence) : on ne l'expose qu'une fois. La comparaison non stricte est voulue, elle
                            // compare les objets par valeur.
                            if (!\in_array($exemptedVehicleCondition, $vehicleConditions)) {
                                $vehicleConditions[] = $exemptedVehicleCondition;
                            }
                        }
                    }
                }

                $locationConditions = [];
                $storageAreaTrafficRegulations = [];

                /** @var Location $location */
                foreach ($measure->getLocations() as $location) {
                    $roadType = $location->getRoadType();
                    $namedStreet = $location->getNamedStreet();
                    $numberedRoad = $location->getNumberedRoad();
                    $rawGeoJSON = $location->getRawGeoJSON();

                    $locationConditions[] = new DatexLocationView(
                        roadType: $roadType,
                        roadName: $namedStreet?->getRoadName(),
                        roadNumber: $numberedRoad?->getRoadNumber(),
                        rawGeoJSONLabel: $rawGeoJSON?->getLabel(),
                        geometry: $location->getGeometry(),
                        wholeCityLabel: $location->getCityLabel(),
                        zoneLabel: $location->getZone()?->getLabel(),
                        referencePoints: $numberedRoad ? ($this->numberedRoadLabelMaker->makeReferencePoints($numberedRoad) ?: null) : null,
                        direction: DirectionEnum::toDatexDirection($namedStreet?->getDirection() ?? $numberedRoad?->getDirection() ?? $rawGeoJSON?->getDirection()),
                    );

                    $storageArea = $location->getStorageArea();

                    if ($storageArea) {
                        $storageAreaTrafficRegulations[] = [$roadType, $storageArea];
                    }
                }

                $validityConditions = [];

                foreach ($measure->getPeriods() as $period) {
                    $overallStartTime = $period->getStartDateTime();
                    $overallEndTime = $period->getEndDateTime();

                    $validPeriods = [];
                    $dailyRange = $period->getDailyRange();
                    $timeSlots = $period->getTimeSlots() ?? [];

                    if ($dailyRange || \count($timeSlots) > 0) {
                        $recurringTimePeriods = [];

                        foreach ($timeSlots as $timeSlot) {
                            $recurringTimePeriods[] = ['startTime' => $timeSlot->getStartTime(), 'endTime' => $timeSlot->getEndTime()];
                        }

                        $validPeriods[] = [
                            'recurringTimePeriods' => $recurringTimePeriods,
                            'recurringDayWeekMonthPeriods' => $dailyRange ? [$dailyRange->getApplicableDays()] : [],
                        ];
                    }

                    $validityConditions[] = new DatexValidityConditionView(
                        $overallStartTime,
                        $overallEndTime,
                        $validPeriods,
                        $period->isPublicHolidaysExcluded(),
                    );
                }

                $trafficRegulations[] = new DatexTrafficRegulationView(
                    $measureType,
                    $locationConditions,
                    $vehicleConditions,
                    $validityConditions,
                    $maxSpeed,
                    $regulationOrder->isZfe(),
                );

                // Chaque aire de stockage sur une Nationale génère une restriction supplémentaire dans la
                // représentation DATEX de l'arrêté.
                foreach ($storageAreaTrafficRegulations as [$roadType, $storageArea]) {
                    $storageAreaLocationCondition = new DatexLocationView(
                        roadType: $roadType,
                        roadName: null,
                        roadNumber: $storageArea->getRoadNumber(),
                        rawGeoJSONLabel: null,
                        geometry: $storageArea->getGeometry(),
                    );

                    $trafficRegulations[] = new DatexTrafficRegulationView(
                        'storageArea',
                        [$storageAreaLocationCondition],
                        $vehicleConditions,
                        $validityConditions,
                    );
                }
            }

            yield new RegulationOrderDatexListItemView(
                uuid: $regulationOrder->getUuid(),
                regulationOrderRecordUuid: $uuid,
                regulationId: $regulationOrder->getIdentifier() . '#' . $regulationOrderRecord->getOrganizationUuid(),
                organization: $regulationOrderRecord->getOrganizationName(),
                source: $regulationOrderRecord->getSource(),
                title: $regulationOrder->getTitle(),
                startDate: $overallDates[$uuid]['overallStartDate'],
                endDate: $overallDates[$uuid]['overallEndDate'],
                trafficRegulations: $trafficRegulations,
            );
        }
    }
}
