<?php

declare(strict_types=1);

namespace App\Domain\Regulation\Repository;

use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Regulation\DTO\RegulationListFiltersDTO;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\User\Organization;

interface RegulationOrderRecordRepositoryInterface
{
    public function add(RegulationOrderRecord $regulationOrderRecord): RegulationOrderRecord;

    public function findOneByUuid(string $uuid): ?RegulationOrderRecord;

    public function findOneByIdentifierInOrganization(string $identifier, Organization $organization): ?RegulationOrderRecord;

    public function findOneUuidByIdentifierInOrganization(string $identifier, Organization $organization): ?string;

    public function findAllRegulations(
        RegulationListFiltersDTO $dto,
    ): array;

    public function findLatestRegulations(array $organizationUuids, int $maxResults): array;

    public function countRegulationsByStatusForOrganizations(array $organizationUuids, \DateTimeInterface $now): array;

    public function findGeneralInformation(string $uuid): ?array;

    public function findOrganizationUuid(string $uuid): ?string;

    public function findUuidsForDatexFormat(
        bool $includePermanent = true,
        bool $includeTemporary = true,
        bool $includeExpired = false,
    ): array;

    public function iterateRegulationOrdersForDatexFormatByUuids(array $uuids): iterable;

    /**
     * Retourne les UUID des arrêtés publiés de toutes les organisations correspondant aux filtres de l'API publique.
     *
     * @return string[]
     */
    public function findUuidsForApi(
        string $vigueurStatus,
        ?string $inseeCode,
        ?CollectivityIdentifier $collectivity,
        ?\DateTimeInterface $dateStart,
        ?\DateTimeInterface $dateEnd,
        ?string $category,
        ?string $measureType,
        \DateTimeInterface $now,
    ): array;

    public function iterateRegulationOrdersForApiByUuids(array $uuids): iterable;

    public function getOverallDatesByRegulationUuids(array $uuids): array;

    public function findRegulationOrdersForCifsIncidentFormat(
        array $allowedSources = [],
        array $excludedIdentifiers = [],
        array $allowedLocationIds = [],
        array $excludedOrgUuids = [],
    ): array;

    public function findRegulationOrdersForLitteralisCleanUp(string $organizationId, \DateTimeInterface $laterThan): array;

    public function doesOneExistInOrganizationWithIdentifier(Organization $organization, string $identifier): bool;

    public function findIdentifiersForSource(string $source): array;

    public function countTotalRegulationOrderRecords(): int;

    public function countPublishedRegulationOrderRecords(): int;

    public function countPermanentRegulationOrderRecords(): int;

    public function countTemporaryRegulationOrderRecords(): int;

    public function countRegulationOrderRecordsForOrganizationDuringCurrentMonth(string $uuid): int;

    public function findAllForMetabaseExport(): array;

    public function findAllMeasuresForMetabaseExport(): array;

    public function detach(RegulationOrderRecord $regulationOrderRecord): void;
}
