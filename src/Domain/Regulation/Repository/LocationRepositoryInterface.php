<?php

declare(strict_types=1);

namespace App\Domain\Regulation\Repository;

use App\Application\Organization\View\MapBboxView;
use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Location\Location;

interface LocationRepositoryInterface
{
    public function add(Location $location): Location;

    public function delete(Location $location): void;

    public function findOneByUuid(string $uuid): ?Location;

    /**
     * @param string[] $organizationUuids when non-empty, restricts the result to the regulation
     *                                    orders owned by these organizations (used to display an
     *                                    organization's own drafts on the map)
     */
    public function findAllForMapAsGeoJSON(
        bool $includePermanentRegulations = false,
        bool $includeTemporaryRegulations = false,
        array $measureTypes = [],
        ?\DateTimeInterface $startDate = null,
        ?\DateTimeInterface $endDate = null,
        RegulationOrderRecordStatusEnum $status = RegulationOrderRecordStatusEnum::PUBLISHED,
        array $organizationUuids = [],
        bool $includeHeavyGoodsVehicles = true,
        ?CollectivityIdentifier $collectivity = null,
    ): string;

    /**
     * Périmètres des zones à faibles émissions (ZFE) à afficher sur la carte, en GeoJSON : le
     * polygone dessiné pour une zone, une enveloppe des rues concernées pour une ville entière.
     * Leurs rues ne sont pas renvoyées par les méthodes de tracés ({@see findAllForMapAsGeoJSON()},
     * {@see findRestrictionsAsMVT()}), pour ne pas masquer les autres restrictions.
     *
     * @param string[] $organizationUuids même rôle que dans {@see findAllForMapAsGeoJSON()}
     */
    public function findZfeZonesForMapAsGeoJSON(
        bool $includePermanentRegulations = false,
        bool $includeTemporaryRegulations = false,
        ?\DateTimeInterface $startDate = null,
        ?\DateTimeInterface $endDate = null,
        RegulationOrderRecordStatusEnum $status = RegulationOrderRecordStatusEnum::PUBLISHED,
        array $organizationUuids = [],
        ?CollectivityIdentifier $collectivity = null,
    ): string;

    public function findGeometriesForRegulationOrderRecord(string $uuid): array;

    /**
     * Returns the bounding box (envelope) of all the geolocated restrictions of a
     * single regulation order record, or null when it has no usable geometry. Used
     * to zoom the public map onto the arrêté's overall extent.
     */
    public function findMapBboxByRegulationOrderRecordUuid(string $uuid): ?MapBboxView;

    /**
     * Returns a Mapbox Vector Tile (MVT) binary blob with the locations of the
     * published regulation orders matching the given filters, restricted to the
     * geographical extent of the (z, x, y) tile.
     */
    public function findRestrictionsAsMVT(
        int $z,
        int $x,
        int $y,
        bool $includePermanentRegulations = false,
        bool $includeTemporaryRegulations = false,
        array $measureTypes = [],
        ?\DateTimeInterface $startDate = null,
        ?\DateTimeInterface $endDate = null,
        bool $includeHeavyGoodsVehicles = true,
        ?CollectivityIdentifier $collectivity = null,
    ): string;

    /**
     * Same as {@see findRestrictionsAsMVT()} but restricted to a single regulation
     * order record (any status). Used by the Word export to render the arrêté's
     * own map as MVT tiles, independently of the public map filters.
     */
    public function findRestrictionsAsMVTForRegulationOrderRecord(
        string $regulationOrderRecordUuid,
        int $z,
        int $x,
        int $y,
    ): string;

    /** @return Location[] */
    public function findAllWithoutGeometry(): array;

    public function findAllWithPolygonGeometry(): array;

    /**
     * Emprises à sens unique (A vers B ou B vers A) délimitées par une section : voies nommées avec un point
     * de début renseigné, et routes numérotées. Les voies entières sont exclues, leur sens est forcé à BOTH.
     *
     * @return Location[]
     */
    public function findAllOneWaySections(): array;
}
