<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository\Regulation;

use App\Application\DateUtilsInterface;
use App\Application\Regulation\Query\GetRegulationOrdersForApiQuery;
use App\Application\Regulation\View\GeneralInfoView;
use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Organization\Enum\OrganizationCodeTypeEnum;
use App\Domain\Regulation\DTO\RegulationListFiltersDTO;
use App\Domain\Regulation\Enum\MeasureTypeEnum;
use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordSourceEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Enum\RegulationOrderTypeEnum;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\RegulationOrderHistory;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use App\Domain\User\Organization;
use App\Infrastructure\Persistence\Doctrine\QueryParameters;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

final class RegulationOrderRecordRepository extends ServiceEntityRepository implements RegulationOrderRecordRepositoryInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private DateUtilsInterface $dateUtils,
        private string $dialogOrgId,
    ) {
        parent::__construct($registry, RegulationOrderRecord::class);
    }

    private const OVERALL_START_DATE_QUERY_TEMPLATE = '
        SELECT MIN(_p%%n.startDateTime)
        FROM App\Domain\Condition\Period\Period _p%%n
        INNER JOIN _p%%n.measure _m%%n
        INNER JOIN _m%%n.regulationOrder _ro%%n
        WHERE _ro%%n.uuid = ro.uuid';

    private const OVERALL_END_DATE_QUERY_TEMPLATE = "
        SELECT MAX(_p%%n.endDateTime)
        FROM App\Domain\Condition\Period\Period _p%%n
        INNER JOIN _p%%n.measure _m%%n
        INNER JOIN _m%%n.regulationOrder _ro%%n
        WHERE _ro%%n.uuid = ro.uuid";

    private const COUNT_LOCATIONS_QUERY = '
        SELECT count(DISTINCT(_loc.uuid))
        FROM App\Domain\Regulation\Location\Location _loc
        INNER JOIN _loc.measure _m
        INNER JOIN _m.regulationOrder _ro
        WHERE _ro.uuid = ro.uuid';

    private const GET_NAMED_STREET_QUERY = "
        FIRST(
            SELECT CONCAT(_ns2.roadName, '#', _ns2.cityLabel, '#',  _ns2.cityCode)
            FROM App\Domain\Regulation\Location\Location _loc2
            INNER JOIN _loc2.namedStreet _ns2
            INNER JOIN _loc2.measure _m2
            INNER JOIN _m2.regulationOrder _ro2
            WHERE _ro2.uuid = ro.uuid
        )";

    private const GET_NUMBERED_ROAD_QUERY = "
            FIRST(
                SELECT CONCAT(_nr3.roadNumber, '#', _nr3.administrator)
                FROM App\Domain\Regulation\Location\Location _loc3
                INNER JOIN _loc3.numberedRoad _nr3
                INNER JOIN _loc3.measure _m3
                INNER JOIN _m3.regulationOrder _ro3
                WHERE _ro3.uuid = ro.uuid
            )";

    private const GET_RAW_GEOJSON_QUERY = "
        FIRST(
            SELECT _rg4.label
            FROM App\Domain\Regulation\Location\Location _loc4
            INNER JOIN _loc4.rawGeoJSON _rg4
            INNER JOIN _loc4.measure _m4
            INNER JOIN _m4.regulationOrder _ro4
            WHERE _ro4.uuid = ro.uuid
        )";

    private const GET_WHOLE_CITY_QUERY = "
        FIRST(
            SELECT _loc5.cityLabel
            FROM App\Domain\Regulation\Location\Location _loc5
            INNER JOIN _loc5.measure _m5
            INNER JOIN _m5.regulationOrder _ro5
            WHERE _ro5.uuid = ro.uuid
            AND _loc5.roadType = 'wholeCity'
        )";

    private const GET_ZONE_QUERY = '
        FIRST(
            SELECT _z6.label
            FROM App\Domain\Regulation\Location\Location _loc6
            INNER JOIN _loc6.zone _z6
            INNER JOIN _loc6.measure _m6
            INNER JOIN _m6.regulationOrder _ro6
            WHERE _ro6.uuid = ro.uuid
        )';

    private function createRegulationListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('roc')
            ->select('roc.uuid, ro.identifier, ro.category, ro.updatable, roc.status, roc.source, o.name as organizationName, o.uuid as organizationUuid')
            ->addSelect(\sprintf('(%s) AS overallStartDate', str_replace('%%n', '10', self::OVERALL_START_DATE_QUERY_TEMPLATE)))
            ->addSelect(\sprintf('(%s) AS overallEndDate', str_replace('%%n', '11', self::OVERALL_END_DATE_QUERY_TEMPLATE)))
            ->addSelect(\sprintf('(%s) as nbLocations', self::COUNT_LOCATIONS_QUERY))
            ->addSelect(\sprintf('(%s) as namedStreet', self::GET_NAMED_STREET_QUERY))
            ->addSelect(\sprintf('(%s) as numberedRoad', self::GET_NUMBERED_ROAD_QUERY))
            ->addSelect(\sprintf('(%s) as rawGeoJSON', self::GET_RAW_GEOJSON_QUERY))
            ->addSelect(\sprintf('(%s) as wholeCity', self::GET_WHOLE_CITY_QUERY))
            ->addSelect(\sprintf('(%s) as zone', self::GET_ZONE_QUERY));
    }

    public function findAllRegulations(
        RegulationListFiltersDTO $dto,
    ): array {
        $query = $this->createRegulationListQueryBuilder();

        $parameters = [];

        // Identifier filter: retrieve all regulation orders whose identifier contains the $identifier search term
        if ($dto->identifier) {
            $query
                // Doctrine doesn't have ILIKE support for Postgres, we use https://github.com/martin-georgiev/postgresql-for-doctrine
                ->andWhere('PG_ILIKE(ro.identifier, :identifierPattern) = TRUE');
            $parameters['identifierPattern'] = '%' . $dto->identifier . '%';
        }

        // Organization filter
        if ($dto->organizationUuid) {
            $query->andWhere('roc.organization = :organizationUuid');
            $parameters['organizationUuid'] = $dto->organizationUuid;
        } elseif ($dto->user) {
            $query->andWhere('roc.organization IN (:organizationUuids)');
            $parameters['organizationUuids'] = $dto->user->getUserOrganizationUuids();
        }

        // Regulation order type filter
        if ($dto->regulationOrderType === RegulationOrderTypeEnum::PERMANENT->value) {
            $query->andWhere('ro.category = :permanentCategory');
            $parameters['permanentCategory'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
        } elseif ($dto->regulationOrderType === RegulationOrderTypeEnum::TEMPORARY->value) {
            $query->andWhere('ro.category <> :permanentCategory');
            $parameters['permanentCategory'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
        }

        // Status filter
        if ($dto->status === RegulationOrderRecordStatusEnum::DRAFT->value) {
            $query
                ->andWhere('roc.status = :draft');
            $parameters['draft'] = RegulationOrderRecordStatusEnum::DRAFT->value;
        } elseif (\in_array($dto->status, [
            RegulationOrderRecordStatusEnum::PUBLISHED->value,
            RegulationListFiltersDTO::STATUS_PUBLISHED_PAST,
            RegulationListFiltersDTO::STATUS_PUBLISHED_CURRENT,
            RegulationListFiltersDTO::STATUS_PUBLISHED_UPCOMING,
        ], true)) {
            $query
                ->andWhere('roc.status = :published');
            $parameters['published'] = RegulationOrderRecordStatusEnum::PUBLISHED->value;

            $overallStartDateExpr = static fn (int $n): string => \sprintf('(%s)', str_replace('%%n', (string) $n, self::OVERALL_START_DATE_QUERY_TEMPLATE));
            $overallEndDateExpr = static fn (int $n): string => \sprintf('(%s)', str_replace('%%n', (string) $n, self::OVERALL_END_DATE_QUERY_TEMPLATE));

            // Mêmes critères "passé" / "en vigueur" / "à venir" que findUuidsForApi()
            // et countRegulationsByStatusForOrganizations().
            if ($dto->status === RegulationListFiltersDTO::STATUS_PUBLISHED_PAST) {
                $query->andWhere(\sprintf('ro.category != :permanentCategory AND %s < :now', $overallEndDateExpr(15)));
                $parameters['permanentCategory'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
                $parameters['now'] = $this->dateUtils->getNow();
            } elseif ($dto->status === RegulationListFiltersDTO::STATUS_PUBLISHED_CURRENT) {
                $query->andWhere(\sprintf('%s <= :now AND (ro.category = :permanentCategory OR %s >= :now)', $overallStartDateExpr(12), $overallEndDateExpr(13)));
                $parameters['permanentCategory'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
                $parameters['now'] = $this->dateUtils->getNow();
            } elseif ($dto->status === RegulationListFiltersDTO::STATUS_PUBLISHED_UPCOMING) {
                $query->andWhere(\sprintf('%s > :now', $overallStartDateExpr(14)));
                $parameters['now'] = $this->dateUtils->getNow();
            }
        }

        $query->setParameters(QueryParameters::fromArray($parameters));

        $query
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro');

        $this->applyOrderBy($query, $dto);

        $query
            ->addGroupBy('ro, roc, o')
            ->setFirstResult($dto->pageSize * ($dto->page - 1))
            ->setMaxResults($dto->pageSize)
            ->getQuery();

        $paginator = new Paginator($query, false);
        $result = [
            'items' => [],
            'count' => \count($paginator),
        ];

        foreach ($paginator as $regulationOrderRecord) {
            array_push($result['items'], $regulationOrderRecord);
        }

        return $result;
    }

    public function findLatestRegulations(array $organizationUuids, int $maxResults): array
    {
        if (0 === \count($organizationUuids)) {
            return [];
        }

        return $this->createRegulationListQueryBuilder()
            // La date de dernière activité vient de l'historique (création, modification,
            // publication) ; les arrêtés sans historique (ex : intégrations) retombent sur createdAt.
            ->addSelect('COALESCE(MAX(roh.date), roc.createdAt) AS HIDDEN lastActivityDate')
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->leftJoin(RegulationOrderHistory::class, 'roh', Join::WITH, 'roh.regulationOrderUuid = ro.uuid')
            ->where('roc.organization IN (:organizationUuids)')
            ->setParameter('organizationUuids', $organizationUuids)
            ->addGroupBy('ro, roc, o')
            ->orderBy('lastActivityDate', 'DESC')
            ->addOrderBy('ro.identifier', 'ASC')
            ->setMaxResults($maxResults)
            ->getQuery()
            ->getResult();
    }

    public function countRegulationsByStatusForOrganizations(array $organizationUuids, \DateTimeInterface $now): array
    {
        if (0 === \count($organizationUuids)) {
            return ['draftCount' => 0, 'currentCount' => 0, 'upcomingCount' => 0];
        }

        $overallStartDateExpr = static fn (int $n): string => \sprintf('(%s)', str_replace('%%n', (string) $n, self::OVERALL_START_DATE_QUERY_TEMPLATE));
        $overallEndDateExpr = static fn (int $n): string => \sprintf('(%s)', str_replace('%%n', (string) $n, self::OVERALL_END_DATE_QUERY_TEMPLATE));

        $draftCount = $this->createQueryBuilder('roc')
            ->select('count(roc.uuid)')
            ->where('roc.organization IN (:organizationUuids)')
            ->andWhere('roc.status = :status')
            ->setParameters(QueryParameters::fromArray([
                'organizationUuids' => $organizationUuids,
                'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            ]))
            ->getQuery()
            ->getSingleScalarResult();

        // Mêmes critères "en vigueur" / "à venir" que findUuidsForApi().
        $currentCount = $this->createQueryBuilder('roc')
            ->select('count(roc.uuid)')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->where('roc.organization IN (:organizationUuids)')
            ->andWhere('roc.status = :status')
            ->andWhere(\sprintf('%s <= :now AND (ro.category = :permanentCategory OR %s >= :now)', $overallStartDateExpr(30), $overallEndDateExpr(31)))
            ->setParameters(QueryParameters::fromArray([
                'organizationUuids' => $organizationUuids,
                'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
                'permanentCategory' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
                'now' => $now,
            ]))
            ->getQuery()
            ->getSingleScalarResult();

        $upcomingCount = $this->createQueryBuilder('roc')
            ->select('count(roc.uuid)')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->where('roc.organization IN (:organizationUuids)')
            ->andWhere('roc.status = :status')
            ->andWhere(\sprintf('%s > :now', $overallStartDateExpr(32)))
            ->setParameters(QueryParameters::fromArray([
                'organizationUuids' => $organizationUuids,
                'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
                'now' => $now,
            ]))
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'draftCount' => (int) $draftCount,
            'currentCount' => (int) $currentCount,
            'upcomingCount' => (int) $upcomingCount,
        ];
    }

    private function applyOrderBy(QueryBuilder $query, RegulationListFiltersDTO $dto): void
    {
        $direction = $dto->sortDir === RegulationListFiltersDTO::SORT_DIR_ASC ? 'ASC' : 'DESC';

        match ($dto->sort) {
            RegulationListFiltersDTO::SORT_IDENTIFIER => $query->orderBy('ro.identifier', $direction),
            RegulationListFiltersDTO::SORT_PERIOD => $query->orderBy('overallStartDate', $direction),
            RegulationListFiltersDTO::SORT_SOURCE => $query->orderBy('roc.source', $direction),
            RegulationListFiltersDTO::SORT_STATUS => $query->orderBy('roc.status', $direction),
            default => $query->orderBy('overallStartDate', 'DESC'),
        };

        $query->addOrderBy('ro.identifier', 'ASC');
    }

    public function findOneByUuid(string $uuid): ?RegulationOrderRecord
    {
        return $this->createQueryBuilder('roc')
            ->addSelect('o', 'ro')
            ->where('roc.uuid = :uuid')
            ->setParameter('uuid', $uuid)
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->leftJoin('ro.measures', 'm')
            ->leftJoin('m.locations', 'l')
            ->leftJoin('l.numberedRoad', 'nr')
            ->leftJoin('l.namedStreet', 'ns')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    public function findOneByIdentifierInOrganization(string $identifier, Organization $organization): ?RegulationOrderRecord
    {
        return $this->createQueryBuilder('roc')
            ->addSelect('o', 'ro')
            ->where('roc.organization = :organization')
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro', 'WITH', 'ro.identifier = :identifier')
            ->leftJoin('ro.measures', 'm')
            ->leftJoin('m.locations', 'l')
            ->leftJoin('l.numberedRoad', 'nr')
            ->leftJoin('l.namedStreet', 'ns')
            ->setParameters(QueryParameters::fromArray([
                'identifier' => $identifier,
                'organization' => $organization,
            ]))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneUuidByIdentifierInOrganization(string $identifier, Organization $organization): ?string
    {
        $row = $this->createQueryBuilder('roc')
            ->select('roc.uuid')
            ->where('roc.organization = :organization')
            ->innerJoin('roc.regulationOrder', 'ro', 'WITH', 'ro.identifier = :identifier')
            ->setParameters(QueryParameters::fromArray([
                'identifier' => $identifier,
                'organization' => $organization,
            ]))
            ->getQuery()
            ->getOneOrNullResult();

        return $row ? $row['uuid'] : null;
    }

    /**
     * @return GeneralInfoView[]
     */
    public function findGeneralInformation(string $uuid): ?array
    {
        return $this->createQueryBuilder('roc')
            ->select(
                \sprintf(
                    '
                    roc.uuid,
                    ro.identifier,
                    org.name as organizationName,
                    org.uuid as organizationUuid,
                    org.logo as organizationLogo,
                    est.address as organizationAddress,
                    est.zipCode as organizationZipCode,
                    est.city as organizationCity,
                    org.departmentName as organizationDepartment,
                    est.addressComplement as organizationAddressComplement,
                    roc.status,
                    roc.source,
                    ro.uuid as regulationOrderUuid,
                    rot.uuid as regulationOrderTemplateUuid,
                    ro.category,
                    ro.subject,
                    ro.otherCategoryText,
                    ro.title,
                    ro.websiteUrl,
                    (%s) as overallStartDate,
                    (%s) as overallEndDate
                ',
                    str_replace('%%n', '10', self::OVERALL_START_DATE_QUERY_TEMPLATE),
                    str_replace('%%n', '11', self::OVERALL_END_DATE_QUERY_TEMPLATE),
                ),
            )
            ->where('roc.uuid = :uuid')
            ->setParameter('uuid', $uuid)
            ->innerJoin('roc.organization', 'org')
            ->leftJoin('org.establishment', 'est')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->leftJoin('ro.regulationOrderTemplate', 'rot')
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    public function findOrganizationUuid(string $uuid): ?string
    {
        $row = $this->createQueryBuilder('roc')
            ->select('o.uuid')
            ->innerJoin('roc.organization', 'o')
            ->where('roc.uuid = :uuid')
            ->setParameter('uuid', $uuid)
            ->getQuery()
            ->getOneOrNullResult();

        return $row ? $row['uuid'] : null;
    }

    /**
     * Taille du lot pour l'hydratation des arrêtés au format DATEX.
     * Permet de limiter la mémoire consommée par Doctrine lorsqu'il y a beaucoup d'arrêtés à traiter.
     */
    private const DATEX_HYDRATION_BATCH_SIZE = 50;

    public function findUuidsForDatexFormat(
        bool $includePermanent = true,
        bool $includeTemporary = true,
        bool $includeExpired = false,
    ): array {
        $qb = $this->createQueryBuilder('roc')
            ->select('DISTINCT roc.uuid')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->innerJoin('ro.measures', 'm')
            ->innerJoin('m.locations', 'loc')
            ->where('roc.status = :status')
            ->andWhere('loc.geometry IS NOT NULL')
            ->orderBy('roc.uuid');

        $parameters = [
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
        ];

        // Filtre permanent/temporaire
        if ($includePermanent && !$includeTemporary) {
            $qb->andWhere('ro.category = :permanentCategory');
            $parameters['permanentCategory'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
        } elseif ($includeTemporary && !$includePermanent) {
            $qb->andWhere('ro.category = :temporaryCategory');
            $parameters['temporaryCategory'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        } elseif (!$includePermanent && !$includeTemporary) {
            $qb->andWhere('1 = 0'); // Si aucun filtre, on ne retourne rien.
        }

        // Filtre expirés
        if (!$includeExpired && $includeTemporary) {
            $overallEndDateExpr = \sprintf('(%s)', str_replace('%%n', '10', self::OVERALL_END_DATE_QUERY_TEMPLATE));
            if ($includePermanent) {
                $qb->andWhere(\sprintf('ro.category = :permanentCategory OR (ro.category = :temporaryCategory AND %s >= :now)', $overallEndDateExpr));
                $parameters['permanentCategory'] ??= RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;
                $parameters['temporaryCategory'] ??= RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
            } else {
                $qb->andWhere(\sprintf('%s >= :now', $overallEndDateExpr));
            }
            $parameters['now'] = $this->dateUtils->getNow();
        }

        $rows = $qb
            ->setParameters(QueryParameters::fromArray($parameters))
            ->getQuery()
            ->getResult();

        return array_column($rows, 'uuid');
    }

    public function iterateRegulationOrdersForDatexFormatByUuids(array $uuids): iterable
    {
        if ($uuids === []) {
            return;
        }

        foreach (array_chunk($uuids, self::DATEX_HYDRATION_BATCH_SIZE) as $chunk) {
            $records = $this->createQueryBuilder('roc')
                ->addSelect('ro', 'm', 'loc', 'v', 'p', 'd', 't', 'nr', 'ns', 'rg', 'sa')
                ->innerJoin('roc.regulationOrder', 'ro')
                ->innerJoin('ro.measures', 'm')
                ->innerJoin('m.locations', 'loc')
                ->leftJoin('loc.namedStreet', 'ns')
                ->leftJoin('loc.numberedRoad', 'nr')
                ->leftJoin('loc.rawGeoJSON', 'rg')
                ->leftJoin('loc.storageArea', 'sa')
                ->leftJoin('m.vehicleSet', 'v')
                ->leftJoin('m.periods', 'p')
                ->leftJoin('p.dailyRange', 'd')
                ->leftJoin('p.timeSlots', 't')
                ->where('roc.uuid IN (:uuids)')
                ->andWhere('loc.geometry IS NOT NULL')
                ->orderBy('roc.uuid')
                ->setParameter('uuids', $chunk, ArrayParameterType::STRING)
                ->getQuery()
                ->getResult();

            foreach ($records as $record) {
                yield $record;
            }

            $this->getEntityManager()->clear();
        }
    }

    public function findUuidsForApi(
        string $vigueurStatus,
        ?string $inseeCode,
        ?CollectivityIdentifier $collectivity,
        ?\DateTimeInterface $dateStart,
        ?\DateTimeInterface $dateEnd,
        ?string $category,
        ?string $measureType,
        \DateTimeInterface $now,
    ): array {
        $collectivityUuids = null;

        if ($collectivity !== null) {
            $collectivityUuids = $this->findPublishedUuidsIntersectingCollectivity($collectivity);

            if ($collectivityUuids === []) {
                return [];
            }
        }

        $overallStartDateExpr = static fn (int $n): string => \sprintf('(%s)', str_replace('%%n', (string) $n, self::OVERALL_START_DATE_QUERY_TEMPLATE));
        $overallEndDateExpr = static fn (int $n): string => \sprintf('(%s)', str_replace('%%n', (string) $n, self::OVERALL_END_DATE_QUERY_TEMPLATE));

        $qb = $this->createQueryBuilder('roc')
            ->select('DISTINCT roc.uuid')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->innerJoin('ro.measures', 'm')
            ->where('roc.status = :status')
            ->orderBy('roc.uuid');

        $parameters = [
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
        ];

        $permanentCategory = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;

        if ($category !== null) {
            $qb->andWhere('ro.category = :category');
            $parameters['category'] = $category;
        }

        if ($measureType !== null) {
            $qb->andWhere('m.type = :measureType');
            $parameters['measureType'] = $measureType;
        }

        if ($inseeCode !== null) {
            $qb->innerJoin('m.locations', 'loc')
                ->leftJoin('loc.namedStreet', 'ns')
                ->andWhere('(ns.cityCode = :inseeCode OR loc.cityCode = :inseeCode OR roc.organization IN (
                    SELECT _org.uuid
                    FROM App\Domain\User\Organization _org
                    WHERE _org.code = :inseeCode AND _org.codeType = :inseeCodeType
                ))');
            $parameters['inseeCode'] = $inseeCode;
            $parameters['inseeCodeType'] = OrganizationCodeTypeEnum::INSEE->value;
        }

        if ($collectivityUuids !== null) {
            $qb->andWhere('roc.uuid IN (:collectivityUuids)');
            $parameters['collectivityUuids'] = $collectivityUuids;
        }

        if ($vigueurStatus === GetRegulationOrdersForApiQuery::STATUS_CURRENT) {
            $qb->andWhere(\sprintf('%s <= :now AND (ro.category = :permanentCategory OR %s >= :now)', $overallStartDateExpr(20), $overallEndDateExpr(21)));
            $parameters['permanentCategory'] = $permanentCategory;
            $parameters['now'] = $now;
        } elseif ($vigueurStatus === GetRegulationOrdersForApiQuery::STATUS_EXPIRED) {
            $qb->andWhere(\sprintf('ro.category != :permanentCategory AND %s < :now', $overallEndDateExpr(22)));
            $parameters['permanentCategory'] = $permanentCategory;
            $parameters['now'] = $now;
        } elseif ($vigueurStatus === GetRegulationOrdersForApiQuery::STATUS_UPCOMING) {
            $qb->andWhere(\sprintf('%s > :now', $overallStartDateExpr(23)));
            $parameters['now'] = $now;
        }

        if ($dateStart !== null) {
            $qb->andWhere(\sprintf('ro.category = :permanentCategory OR %s >= :dateStart', $overallEndDateExpr(24)));
            $parameters['permanentCategory'] ??= $permanentCategory;
            $parameters['dateStart'] = $dateStart;
        }

        if ($dateEnd !== null) {
            $qb->andWhere(\sprintf('%s <= :dateEnd', $overallStartDateExpr(25)));
            $parameters['dateEnd'] = $dateEnd;
        }

        $rows = $qb
            ->setParameters(QueryParameters::fromArray($parameters))
            ->getQuery()
            ->getResult();

        return array_column($rows, 'uuid');
    }

    /**
     * @return string[]
     */
    private function findPublishedUuidsIntersectingCollectivity(CollectivityIdentifier $collectivity): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT roc.uuid
            FROM regulation_order_record AS roc
            INNER JOIN measure AS m ON m.regulation_order_uuid = roc.regulation_order_uuid
            INNER JOIN location AS l ON l.measure_uuid = m.uuid
            INNER JOIN fr_collectivity AS c ON c.type = :collectivityType AND c.code = :collectivityCode
            WHERE roc.status = :status
            AND l.geometry IS NOT NULL
            AND ST_Intersects(l.geometry, c.geometry)',
            [
                'collectivityType' => $collectivity->type->value,
                'collectivityCode' => $collectivity->code,
                'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            ],
        );
    }

    public function iterateRegulationOrdersForApiByUuids(array $uuids): iterable
    {
        foreach (array_chunk($uuids, self::DATEX_HYDRATION_BATCH_SIZE) as $chunk) {
            $records = $this->createQueryBuilder('roc')
                ->addSelect('org', 'ro', 'm', 'loc', 'v', 'p', 'd', 't', 'nr', 'ns', 'rg', 'sa')
                ->innerJoin('roc.organization', 'org')
                ->innerJoin('roc.regulationOrder', 'ro')
                ->innerJoin('ro.measures', 'm')
                ->leftJoin('m.locations', 'loc')
                ->leftJoin('loc.namedStreet', 'ns')
                ->leftJoin('loc.numberedRoad', 'nr')
                ->leftJoin('loc.rawGeoJSON', 'rg')
                ->leftJoin('loc.storageArea', 'sa')
                ->leftJoin('m.vehicleSet', 'v')
                ->leftJoin('m.periods', 'p')
                ->leftJoin('p.dailyRange', 'd')
                ->leftJoin('p.timeSlots', 't')
                ->where('roc.uuid IN (:uuids)')
                ->orderBy('roc.uuid')
                ->setParameter('uuids', $chunk, ArrayParameterType::STRING)
                ->getQuery()
                ->getResult();

            foreach ($records as $record) {
                yield $record;
            }

            $this->getEntityManager()->clear();
        }
    }

    public function getOverallDatesByRegulationUuids(array $uuids): array
    {
        $rows = $this->createQueryBuilder('roc')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->select('roc.uuid, ro.category')
            ->addSelect(\sprintf('(%s) AS overallStartDate', str_replace('%%n', '10', self::OVERALL_START_DATE_QUERY_TEMPLATE)))
            ->addSelect(\sprintf('(%s) AS overallEndDate', str_replace('%%n', '11', self::OVERALL_END_DATE_QUERY_TEMPLATE)))
            ->where('roc.uuid IN (:uuids)')
            ->setParameter('uuids', $uuids, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        // Return array of $uuid => {overallStartDate, overallEndDate}
        $result = [];

        foreach ($rows as $row) {
            $startDate = $row['overallStartDate'] ? new \DateTimeImmutable($row['overallStartDate']) : null;
            $endDate = null;

            if ($row['overallEndDate'] && $row['category'] !== RegulationOrderCategoryEnum::PERMANENT_REGULATION->value) {
                $endDate = new \DateTimeImmutable($row['overallEndDate']);
            }

            $result[$row['uuid']] = [
                'uuid' => $row['uuid'],
                'overallStartDate' => $startDate,
                'overallEndDate' => $endDate,
            ];
        }

        return $result;
    }

    public function findRegulationOrdersForCifsIncidentFormat(
        array $allowedSources = [],
        array $excludedIdentifiers = [],
        array $allowedLocationIds = [],
        array $excludedOrgUuids = [],
    ): array {
        return $this->createQueryBuilder('roc')
            ->addSelect('ro', 'loc', 'm', 'p', 'd', 't', 'sa')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->innerJoin('ro.measures', 'm')
            ->innerJoin('m.locations', 'loc')
            ->leftJoin('m.vehicleSet', 'v')
            ->leftJoin('m.periods', 'p')
            ->leftJoin('p.dailyRange', 'd')
            ->leftJoin('p.timeSlots', 't')
            ->leftJoin('loc.storageArea', 'sa')
            ->where(
                'roc.status = :status',
                \sprintf('(%s) >= :today', str_replace('%%n', '10', self::OVERALL_END_DATE_QUERY_TEMPLATE)),
                'loc.geometry IS NOT NULL',
                'loc.roadType NOT IN (:excludedRoadTypes) OR (loc.roadType = :rawGeoJSONRoadType AND roc.source = :litteralisSource)',
                $allowedSources ? 'roc.source in (:allowedSources)' : null,
                $excludedIdentifiers ? 'ro.identifier NOT IN (:excludedIdentifiers)' : null,
                $allowedLocationIds ? 'loc.uuid IN (:allowedLocationIds)' : null,
                $excludedOrgUuids ? 'roc.organization NOT IN (:excludedOrgUuids)' : null,
                'm.type IN (:measureTypes)',
                'v IS NULL or JSON_ARRAY_LENGTH(v.restrictedTypes) = 0',
            )
            ->setParameters(QueryParameters::fromArray([
                ...($allowedSources ? ['allowedSources' => $allowedSources] : []),
                ...($excludedIdentifiers ? ['excludedIdentifiers' => $excludedIdentifiers] : []),
                ...($allowedLocationIds ? ['allowedLocationIds' => $allowedLocationIds] : []),
                ...($excludedOrgUuids ? ['excludedOrgUuids' => $excludedOrgUuids] : []),
                'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
                'measureTypes' => [MeasureTypeEnum::NO_ENTRY->value, MeasureTypeEnum::ALTERNATE_ROAD->value, MeasureTypeEnum::ONE_WAY->value],
                'today' => $this->dateUtils->getNow(),
                'excludedRoadTypes' => [RoadTypeEnum::RAW_GEOJSON->value],
                // Allow RawGeoJSON locations only for Litteralis source
                'rawGeoJSONRoadType' => RoadTypeEnum::RAW_GEOJSON->value,
                'litteralisSource' => RegulationOrderRecordSourceEnum::LITTERALIS->value,
            ]))
            ->orderBy('loc.uuid') // Predictable order
            ->getQuery()
            ->getResult()
        ;
    }

    public function findRegulationOrdersForLitteralisCleanUp(string $organizationId, \DateTimeInterface $laterThan): array
    {
        return $this->createQueryBuilder('roc')
            ->addSelect('ro')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->where(
                'roc.source = :source',
                'roc.organization = :organizationId',
                'roc.status = :status',
                \sprintf('ro.category = :permanentCategory OR (%s) >= :laterThan', str_replace('%%n', '10', self::OVERALL_END_DATE_QUERY_TEMPLATE)),
            )
            ->setParameters(QueryParameters::fromArray([
                'source' => RegulationOrderRecordSourceEnum::LITTERALIS->value,
                'organizationId' => $organizationId,
                'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
                'laterThan' => $laterThan,
                'permanentCategory' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
            ]))
            ->getQuery()
            ->getResult()
        ;
    }

    public function add(RegulationOrderRecord $regulationOrderRecord): RegulationOrderRecord
    {
        $this->getEntityManager()->persist($regulationOrderRecord);

        return $regulationOrderRecord;
    }

    public function doesOneExistInOrganizationWithIdentifier(
        Organization $organization,
        string $identifier,
    ): bool {
        return $this->findOneUuidByIdentifierInOrganization($identifier, $organization) !== null;
    }

    public function findIdentifiersForSource(string $source): array
    {
        return $this->createQueryBuilder('roc')
            ->select('ro.identifier')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->where('roc.source = :source')
            ->setParameter('source', $source)
            ->getQuery()
            ->getSingleColumnResult();
    }

    public function countTotalRegulationOrderRecords(): int
    {
        return $this->createQueryBuilder('roc')
            ->select('count(DISTINCT(roc.uuid))')
            ->where('o.uuid <> :uuid')
            ->setParameter('uuid', $this->dialogOrgId)
            ->innerJoin('roc.organization', 'o')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countPublishedRegulationOrderRecords(): int
    {
        return $this->createQueryBuilder('roc')
            ->select('count(DISTINCT(roc.uuid))')
            ->where('roc.status = :status')
            ->andWhere('o.uuid <> :uuid')
            ->setParameter('uuid', $this->dialogOrgId)
            ->innerJoin('roc.organization', 'o')
            ->setParameter('status', RegulationOrderRecordStatusEnum::PUBLISHED->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countPermanentRegulationOrderRecords(): int
    {
        return $this->createQueryBuilder('roc')
            ->select('count(DISTINCT(roc.uuid))')
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->where(
                'o.uuid <> :uuid',
                'ro.category = :permanentCategory',
            )
            ->setParameters(QueryParameters::fromArray([
                'uuid' => $this->dialogOrgId,
                'permanentCategory' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
            ]))
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countTemporaryRegulationOrderRecords(): int
    {
        return $this->createQueryBuilder('roc')
            ->select('count(DISTINCT(roc.uuid))')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->innerJoin('roc.organization', 'o')
            ->where(
                'o.uuid <> :uuid',
                'ro.category <> :permanentCategory',
            )
            ->setParameters(QueryParameters::fromArray([
                'uuid' => $this->dialogOrgId,
                'permanentCategory' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
            ]))
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countRegulationOrderRecordsForOrganizationDuringCurrentMonth(string $uuid): int
    {
        $now = $this->dateUtils->getNow();
        $startDate = $now->modify('first day of this month');
        $endDate = $now->modify('last day of this month');

        return $this->createQueryBuilder('ror')
           ->select('COUNT(ror) + 1 AS number_of_records')
           ->where('ror.organization = :uuid')
           ->andWhere('ror.createdAt BETWEEN :startDate AND :endDate')
           ->setParameters(QueryParameters::fromArray(['startDate' => $startDate, 'endDate' => $endDate, 'uuid' => $uuid]))
           ->getQuery()
           ->getSingleScalarResult()
        ;
    }

    public function findAllForMetabaseExport(): array
    {
        $query = $this->createQueryBuilder('roc')
            ->select(
                'roc.uuid AS record_uuid',
                'o.uuid AS organization_uuid',
                'ro.uuid AS regulation_order_uuid',
                'roc.status',
                'ro.category',
                'ro.subject',
                'roc.source',
                'roc.createdAt AS created_at',
            )
            ->addSelect(\sprintf('(%s) AS overall_start_date', str_replace('%%n', '20', self::OVERALL_START_DATE_QUERY_TEMPLATE)))
            ->addSelect(\sprintf('(%s) AS overall_end_date', str_replace('%%n', '21', self::OVERALL_END_DATE_QUERY_TEMPLATE)))
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->where('o.uuid <> :dialogOrgId')
            ->setParameter('dialogOrgId', $this->dialogOrgId)
            ->addGroupBy('roc', 'ro', 'o')
            ->getQuery();

        $rows = $query->getResult();

        return array_map(function (array $row): array {
            $createdAt = $row['created_at'] ?? null;
            $overallStart = $row['overall_start_date'] ?? null;
            $overallEnd = $row['overall_end_date'] ?? null;

            return [
                'record_uuid' => $row['record_uuid'],
                'organization_uuid' => $row['organization_uuid'],
                'regulation_order_uuid' => $row['regulation_order_uuid'],
                'status' => $row['status'],
                'category' => $row['category'],
                'subject' => $row['subject'],
                'source' => $row['source'],
                'created_at' => $createdAt instanceof \DateTimeInterface ? $createdAt->format(\DateTimeInterface::ATOM) : (string) $createdAt,
                'overall_start_date' => $overallStart instanceof \DateTimeInterface ? $overallStart->format(\DateTimeInterface::ATOM) : ($overallStart ? (string) $overallStart : null),
                'overall_end_date' => $overallEnd instanceof \DateTimeInterface ? $overallEnd->format(\DateTimeInterface::ATOM) : ($overallEnd ? (string) $overallEnd : null),
                'is_permanent' => $row['category'] === RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
            ];
        }, $rows);
    }

    public function findAllMeasuresForMetabaseExport(): array
    {
        $rows = $this->createQueryBuilder('roc')
            ->select(
                'roc.uuid AS record_uuid',
                'm.type AS measure_type',
                'm.maxSpeed AS max_speed',
                'vs.restrictedTypes AS restricted_types',
                'vs.exemptedTypes AS exempted_types',
                'vs.heavyweightMaxWeight AS heavyweight_max_weight',
            )
            ->innerJoin('roc.organization', 'o')
            ->innerJoin('roc.regulationOrder', 'ro')
            ->innerJoin('ro.measures', 'm')
            ->leftJoin('m.vehicleSet', 'vs')
            ->where('o.uuid <> :dialogOrgId')
            ->setParameter('dialogOrgId', $this->dialogOrgId)
            ->getQuery()
            ->getResult();

        return array_map(fn (array $row): array => [
            'record_uuid' => $row['record_uuid'],
            'measure_type' => $row['measure_type'],
            'max_speed' => $row['max_speed'],
            'restricted_types' => $row['restricted_types'] ?? [],
            'exempted_types' => $row['exempted_types'] ?? [],
            'heavyweight_max_weight' => $row['heavyweight_max_weight'],
        ], $rows);
    }

    public function detach(RegulationOrderRecord $regulationOrderRecord): void
    {
        $this->getEntityManager()->detach($regulationOrderRecord);
    }
}
