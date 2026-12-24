<?php

declare(strict_types=1);

namespace App\Domain\Country\France\Repository;

use App\Application\Organization\View\MapBboxView;
use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;

interface CollectivityRepositoryInterface
{
    public function findName(CollectivityIdentifier $identifier): ?string;

    public function findMapBbox(CollectivityIdentifier $identifier): ?MapBboxView;

    public function countByType(CollectivityTypeEnum $type): int;

    /**
     * @return array<array{code: string, name: string}> collectivités du type donné, triées par code
     */
    public function findAllByType(CollectivityTypeEnum $type): array;

    /**
     * Remplace les collectivités du type donné par des entités GeoJSON (features)
     * portant chacune les propriétés `code` et `nom`.
     *
     * @param iterable<string> $features JSON brut de chaque entité
     *
     * @return int nombre de collectivités importées
     */
    public function replaceAllFromGeoJSONFeatures(CollectivityTypeEnum $type, iterable $features): int;
}
