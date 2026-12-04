<?php

declare(strict_types=1);

namespace App\Application\Regulation\Query;

use App\Application\DateUtilsInterface;
use App\Application\Regulation\NumberedRoadLabelMaker;
use App\Application\Regulation\PeriodPublicHolidaysProvider;
use App\Application\Regulation\View\RegulationCsvRowView;
use App\Application\Regulation\View\VehicleSetView;
use App\Application\StorageInterface;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use App\Domain\Regulation\Location\Location;
use App\Domain\Regulation\Measure;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use App\Domain\Regulation\Repository\StorageRegulationOrderRepositoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class GetRegulationOrdersForCsvExportQueryHandler
{
    public function __construct(
        private RegulationOrderRecordRepositoryInterface $regulationOrderRecordRepository,
        private StorageRegulationOrderRepositoryInterface $storageRegulationOrderRepository,
        private StorageInterface $storage,
        private DateUtilsInterface $dateUtils,
        private NumberedRoadLabelMaker $numberedRoadLabelMaker,
        private TranslatorInterface $translator,
        private PeriodPublicHolidaysProvider $publicHolidaysProvider,
    ) {
    }

    /**
     * @return RegulationCsvRowView[]
     */
    public function __invoke(GetRegulationOrdersForCsvExportQuery $query): array
    {
        $uuids = $this->regulationOrderRecordRepository->findUuidsForApi(
            vigueurStatus: $query->vigueurStatus,
            inseeCode: $query->inseeCode,
            collectivity: $query->collectivity,
            dateStart: $query->dateStart,
            dateEnd: $query->dateEnd,
            category: $query->category,
            measureType: $query->measureType,
            now: $this->dateUtils->getNow(),
        );

        if ($uuids === []) {
            return [];
        }

        $overallDates = $this->regulationOrderRecordRepository->getOverallDatesByRegulationUuids($uuids);
        $pdfInfoByRegulationOrderRecord = $this->storageRegulationOrderRepository->getStoragesByRegulationOrderRecordUuids($uuids);

        $rows = [];

        /** @var RegulationOrderRecord $record */
        foreach ($this->regulationOrderRecordRepository->iterateRegulationOrdersForApiByUuids($uuids) as $record) {
            // Le filtre poids lourds s'appuie sur les types restreints, stockés en tableau
            // sérialisé : il ne peut donc pas être appliqué de manière fiable en SQL.
            if (!$query->includeHeavyGoodsVehicle && $this->restrictsHeavyGoodsVehicle($record)) {
                continue;
            }

            $regulationOrder = $record->getRegulationOrder();
            $dates = $overallDates[$record->getUuid()] ?? ['overallStartDate' => null, 'overallEndDate' => null];
            $linkPdf = $this->resolveLinkPdf($pdfInfoByRegulationOrderRecord[$record->getUuid()] ?? null);

            /** @var Measure $measure */
            foreach ($regulationOrder->getMeasures() as $measure) {
                $vehicleSet = VehicleSetView::fromEntity($measure->getVehicleSet());
                [$isPublicHolidaysExcluded, $excludedPublicHolidays] = $this->getExcludedPublicHolidays($measure);

                foreach ($measure->getLocations() as $location) {
                    $rows[] = new RegulationCsvRowView(
                        regulationOrderUuid: $record->getUuid(),
                        title: $regulationOrder->getTitle(),
                        category: $regulationOrder->getCategory(),
                        status: $record->getStatus(),
                        startDate: $dates['overallStartDate'],
                        endDate: $dates['overallEndDate'],
                        organizationName: $record->getOrganizationName() ?? '',
                        organizationSiret: $record->getOrganization()->getSiret() ?? '',
                        linkPdf: $linkPdf,
                        measureUuid: $measure->getUuid(),
                        measureType: $measure->getType(),
                        locationUuid: $location->getUuid(),
                        locationType: $location->getRoadType(),
                        locationLabel: $this->buildLocationLabel($location),
                        geometry: $location->getGeometry() ?? '',
                        vehicleSet: $vehicleSet,
                        isPublicHolidaysExcluded: $isPublicHolidaysExcluded,
                        excludedPublicHolidays: $excludedPublicHolidays,
                        locationStart: $this->buildPointLabel($location, from: true),
                        locationEnd: $this->buildPointLabel($location, from: false),
                        direction: $location->getNamedStreet()?->getDirection() ?? $location->getNumberedRoad()?->getDirection() ?? $location->getRawGeoJSON()?->getDirection(),
                    );
                }
            }
        }

        return $rows;
    }

    /**
     * @return array{bool, string[]}
     */
    private function getExcludedPublicHolidays(Measure $measure): array
    {
        $isExcluded = false;
        $dates = [];

        foreach ($measure->getPeriods() as $period) {
            $isExcluded = $isExcluded || $period->isPublicHolidaysExcluded();

            foreach ($this->publicHolidaysProvider->getExcludedPublicHolidays($period) as $date) {
                $dates[] = $date->format('Y-m-d');
            }
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return [$isExcluded, $dates];
    }

    private function restrictsHeavyGoodsVehicle(RegulationOrderRecord $record): bool
    {
        /** @var Measure $measure */
        foreach ($record->getRegulationOrder()->getMeasures() as $measure) {
            $vehicleSet = $measure->getVehicleSet();

            if ($vehicleSet && \in_array(VehicleTypeEnum::HEAVY_GOODS_VEHICLE->value, $vehicleSet->getRestrictedTypes(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{path: ?string, url: ?string}|null $pdfInfo
     */
    private function resolveLinkPdf(?array $pdfInfo): string
    {
        if ($pdfInfo === null) {
            return '';
        }

        // Un document source hébergé chez un tiers (URL) prime sur le fichier stocké par DiaLog.
        if (!empty($pdfInfo['url'])) {
            return $pdfInfo['url'];
        }

        if (!empty($pdfInfo['path'])) {
            return $this->storage->getUrl($pdfInfo['path']);
        }

        return '';
    }

    private function buildLocationLabel(Location $location): string
    {
        if ($namedStreet = $location->getNamedStreet()) {
            return trim(implode(', ', array_filter([
                $namedStreet->getRoadName(),
                $namedStreet->getCityLabel(),
            ])));
        }

        if ($numberedRoad = $location->getNumberedRoad()) {
            return $this->numberedRoadLabelMaker->make($numberedRoad);
        }

        if ($zone = $location->getZone()) {
            return $zone->getLabel();
        }

        if ($rawGeoJSON = $location->getRawGeoJSON()) {
            return $rawGeoJSON->getLabel();
        }

        if ($location->getRoadType() === RoadTypeEnum::WHOLE_CITY->value) {
            return $location->getCityLabel() ?? '';
        }

        return '';
    }

    /**
     * Libellé du point A ($from = true) ou du point B d'une emprise délimitée par une section :
     * numéro ou voie transversale pour une voie nommée, point de repère pour une route numérotée.
     */
    private function buildPointLabel(Location $location, bool $from): string
    {
        if ($namedStreet = $location->getNamedStreet()) {
            $houseNumber = $from ? $namedStreet->getFromHouseNumber() : $namedStreet->getToHouseNumber();

            if ($houseNumber) {
                return $this->translator->trans('regulation.location.point.house_number', ['%houseNumber%' => $houseNumber]);
            }

            return ($from ? $namedStreet->getFromRoadName() : $namedStreet->getToRoadName()) ?? '';
        }

        if ($numberedRoad = $location->getNumberedRoad()) {
            return $this->numberedRoadLabelMaker->makeReferencePoint($numberedRoad, $from);
        }

        return '';
    }
}
