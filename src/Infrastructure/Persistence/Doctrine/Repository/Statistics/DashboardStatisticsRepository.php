<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository\Statistics;

use App\Domain\Regulation\Enum\ActionTypeEnum;
use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordSourceEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Enum\VehicleTypeEnum;
use App\Domain\Statistics\Repository\DashboardStatisticsRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class DashboardStatisticsRepository implements DashboardStatisticsRepositoryInterface
{
    private const UNKNOWN = 'unknown';
    private const ALL_VEHICLES = 'all';

    // Arrêtés publiés, hors organisation DiaLog. Les imports lancés en ligne de commande
    // n'écrivent pas d'historique : la date de création sert alors de date de publication.
    //
    // Cette date n'est fiable que pour les arrêtés saisis dans DiaLog : les imports (Litteralis, JOP)
    // suppriment puis recréent leurs arrêtés à chaque passage, qui portent donc la date du dernier import.
    // Les décomptes sur une période se limitent pour cette raison à la source « dialog ».
    private const PUBLISHED_CTE = <<<'SQL'
        WITH published AS (
            SELECT
                ror.organization_uuid,
                ror.source,
                ro.uuid AS regulation_order_uuid,
                ro.category,
                ro.subject,
                COALESCE(h.published_at, ror.created_at) AS published_at
            FROM regulation_order_record ror
            INNER JOIN regulation_order ro ON ro.uuid = ror.regulation_order_uuid
            LEFT JOIN (
                SELECT regulation_order_uuid, MAX(date) AS published_at
                FROM regulation_order_history
                WHERE action = :publishAction
                GROUP BY regulation_order_uuid
            ) h ON h.regulation_order_uuid = ro.uuid
            WHERE ror.status = :published
            AND ror.organization_uuid <> :dialogOrgId
        )
        SQL;

    // Condition « la date %s tombe dans la période », du premier au dernier jour inclus.
    // Les jours sont ceux du fuseau de l'utilisateur : minuit à Paris tombe la veille en UTC.
    private const IN_PERIOD = <<<'SQL'
        %1$s AT TIME ZONE :timezone >= CAST(:since AS TIMESTAMP)
        AND %1$s AT TIME ZONE :timezone < CAST(:until AS TIMESTAMP) + INTERVAL '1 day'
        SQL;

    public function __construct(
        private Connection $connection,
        private string $dialogOrgId,
        private string $clientTimezone,
    ) {
    }

    public function countRegulationOrders(\DateTimeInterface $now): array
    {
        // En vigueur : déjà commencé et, pour un arrêté temporaire, pas encore terminé.
        $row = $this->connection->fetchAssociative(
            self::PUBLISHED_CTE . <<<'SQL'
                , dates AS (
                    SELECT m.regulation_order_uuid, MIN(p.start_datetime) AS start_date, MAX(p.end_datetime) AS end_date
                    FROM measure m
                    INNER JOIN period p ON p.measure_uuid = m.uuid
                    GROUP BY m.regulation_order_uuid
                )
                SELECT
                    COUNT(*) AS published,
                    COUNT(*) FILTER (WHERE pub.category = :permanent) AS permanent,
                    COUNT(*) FILTER (
                        WHERE (d.start_date IS NULL OR d.start_date <= CAST(:now AS TIMESTAMPTZ))
                        AND (pub.category = :permanent OR d.end_date IS NULL OR d.end_date >= CAST(:now AS TIMESTAMPTZ))
                    ) AS in_force,
                    (
                        SELECT COUNT(*)
                        FROM regulation_order_record
                        WHERE status = :draft
                        AND organization_uuid <> :dialogOrgId
                    ) AS drafts
                FROM published pub
                LEFT JOIN dates d ON d.regulation_order_uuid = pub.regulation_order_uuid
                SQL,
            [
                ...$this->publishedParameters(),
                'permanent' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
                'draft' => RegulationOrderRecordStatusEnum::DRAFT->value,
                'now' => $now->format(\DateTimeInterface::ATOM),
            ],
        );

        return [
            'published' => (int) $row['published'],
            'permanent' => (int) $row['permanent'],
            'inForce' => (int) $row['in_force'],
            'drafts' => (int) $row['drafts'],
        ];
    }

    public function countPublicationsByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::PUBLISHED_CTE . \sprintf(
                <<<'SQL'
                    SELECT
                        TO_CHAR(pub.published_at AT TIME ZONE :timezone, 'YYYY-MM') AS month,
                        COUNT(*) FILTER (WHERE pub.category <> :permanent) AS temporary,
                        COUNT(*) FILTER (WHERE pub.category = :permanent) AS permanent
                    FROM published pub
                    WHERE pub.source = :dialogSource
                    AND %s
                    GROUP BY 1
                    ORDER BY 1
                    SQL,
                $this->inPeriod('pub.published_at'),
            ),
            [
                ...$this->publishedParameters(),
                ...$this->periodParameters($since, $until),
                'permanent' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
                'dialogSource' => RegulationOrderRecordSourceEnum::DIALOG->value,
            ],
        );

        $months = [];

        foreach ($rows as $row) {
            $months[$row['month']] = [
                'temporary' => (int) $row['temporary'],
                'permanent' => (int) $row['permanent'],
            ];
        }

        return $months;
    }

    public function countOrganizationsByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        return $this->cumulateByMonth(
            <<<'SQL'
                SELECT o.created_at AS date, 'total' AS series
                FROM organization o
                WHERE o.uuid <> :dialogOrgId
                SQL,
            ['dialogOrgId' => $this->dialogOrgId],
            $since,
            $until,
        );
    }

    public function countUsersByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        return $this->cumulateByMonth(
            <<<'SQL'
                SELECT u.registration_date AS date, 'total' AS series
                FROM "user" u
                SQL,
            [],
            $since,
            $until,
        );
    }

    public function countRegistrations(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        $row = $this->connection->fetchAssociative(
            \sprintf(
                <<<'SQL'
                    SELECT
                        (SELECT COUNT(*) FROM organization o WHERE o.uuid <> :dialogOrgId AND %s) AS organizations,
                        (SELECT COUNT(*) FROM "user" u WHERE %s) AS users
                    SQL,
                $this->inPeriod('o.created_at'),
                $this->inPeriod('u.registration_date'),
            ),
            [...$this->periodParameters($since, $until), 'dialogOrgId' => $this->dialogOrgId],
        );

        return [
            'organizations' => (int) $row['organizations'],
            'users' => (int) $row['users'],
        ];
    }

    public function countApiUsageByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        return $this->groupByMonth($this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT TO_CHAR(day, 'YYYY-MM') AS month, type AS series, SUM(count) AS count
                FROM api_usage_daily
                WHERE day BETWEEN CAST(:since AS DATE) AND CAST(:until AS DATE)
                GROUP BY 1, 2
                ORDER BY 1, 2
                SQL,
            $this->dayParameters($since, $until),
        ));
    }

    public function countPublishedRegulationOrdersBySubject(): array
    {
        // L'objet est tantôt absent (NULL), tantôt enregistré vide : les deux cas sont « non renseigné ».
        return $this->countByItem(
            self::PUBLISHED_CTE . <<<'SQL'
                SELECT COALESCE(NULLIF(pub.subject, ''), :unknown) AS item, COUNT(*) AS count
                FROM published pub
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            [...$this->publishedParameters(), 'unknown' => self::UNKNOWN],
        );
    }

    public function countPublishedRegulationOrdersBySource(): array
    {
        return $this->countByItem(
            self::PUBLISHED_CTE . <<<'SQL'
                SELECT pub.source AS item, COUNT(*) AS count
                FROM published pub
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            $this->publishedParameters(),
        );
    }

    public function countMeasuresByType(): array
    {
        return $this->countByItem(
            self::PUBLISHED_CTE . <<<'SQL'
                SELECT m.type AS item, COUNT(*) AS count
                FROM published pub
                INNER JOIN measure m ON m.regulation_order_uuid = pub.regulation_order_uuid
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            $this->publishedParameters(),
        );
    }

    public function countLocationsByRoadType(): array
    {
        return $this->countByItem(
            self::PUBLISHED_CTE . <<<'SQL'
                SELECT l.road_type AS item, COUNT(*) AS count
                FROM published pub
                INNER JOIN measure m ON m.regulation_order_uuid = pub.regulation_order_uuid
                INNER JOIN location l ON l.measure_uuid = m.uuid
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            $this->publishedParameters(),
        );
    }

    public function countMeasuresByVehicleType(): array
    {
        // Même règle que SaveVehicleSetCommand : aucun type restreint = tous les véhicules.
        return $this->countByItem(
            self::PUBLISHED_CTE . <<<'SQL'
                SELECT COALESCE(t.vehicle_type, :allVehicles) AS item, COUNT(DISTINCT m.uuid) AS count
                FROM published pub
                INNER JOIN measure m ON m.regulation_order_uuid = pub.regulation_order_uuid
                LEFT JOIN vehicle_set vs ON vs.measure_uuid = m.uuid
                LEFT JOIN LATERAL json_array_elements_text(
                    CASE WHEN json_typeof(vs.restricted_types) = 'array' THEN vs.restricted_types ELSE CAST('[]' AS JSON) END
                ) AS t(vehicle_type) ON TRUE
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            [...$this->publishedParameters(), 'allVehicles' => self::ALL_VEHICLES],
        );
    }

    public function countHeavyGoodsMeasuresByMaxWeight(): array
    {
        return $this->countByItem(
            self::PUBLISHED_CTE . <<<'SQL'
                SELECT COALESCE(CAST(vs.heavyweight_max_weight AS TEXT), :unknown) AS item, COUNT(DISTINCT m.uuid) AS count
                FROM published pub
                INNER JOIN measure m ON m.regulation_order_uuid = pub.regulation_order_uuid
                INNER JOIN vehicle_set vs ON vs.measure_uuid = m.uuid
                WHERE CAST(vs.restricted_types AS JSONB) @> CAST(:heavyGoodsVehicle AS JSONB)
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            [
                ...$this->publishedParameters(),
                'unknown' => self::UNKNOWN,
                'heavyGoodsVehicle' => json_encode([VehicleTypeEnum::HEAVY_GOODS_VEHICLE->value]),
            ],
        );
    }

    public function countOrganizations(\DateTimeInterface $now): array
    {
        // Une organisation est « active » si elle a publié dans les 90 derniers jours.
        $row = $this->connection->fetchAssociative(
            self::PUBLISHED_CTE . <<<'SQL'
                , organization_stats AS (
                    SELECT organization_uuid, MAX(published_at) AS last_published_at
                    FROM published
                    GROUP BY organization_uuid
                )
                SELECT
                    COUNT(*) AS total,
                    COUNT(*) FILTER (
                        WHERE EXISTS (SELECT 1 FROM regulation_order_record ror WHERE ror.organization_uuid = o.uuid)
                    ) AS with_regulation_order,
                    COUNT(s.organization_uuid) AS with_published_regulation_order,
                    COUNT(*) FILTER (
                        WHERE s.last_published_at >= CAST(:now AS TIMESTAMPTZ) - INTERVAL '90 days'
                    ) AS active
                FROM organization o
                LEFT JOIN organization_stats s ON s.organization_uuid = o.uuid
                WHERE o.uuid <> :dialogOrgId
                SQL,
            [...$this->publishedParameters(), 'now' => $now->format(\DateTimeInterface::ATOM)],
        );

        return [
            'total' => (int) $row['total'],
            'withRegulationOrder' => (int) $row['with_regulation_order'],
            'withPublishedRegulationOrder' => (int) $row['with_published_regulation_order'],
            'active' => (int) $row['active'],
        ];
    }

    public function countOrganizationsByCodeType(): array
    {
        return $this->countByItem(
            <<<'SQL'
                SELECT COALESCE(o.code_type, :unknown) AS item, COUNT(*) AS count
                FROM organization o
                WHERE o.uuid <> :dialogOrgId
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            ['unknown' => self::UNKNOWN, 'dialogOrgId' => $this->dialogOrgId],
        );
    }

    public function findMostActiveOrganizations(\DateTimeInterface $since, \DateTimeInterface $until, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::PUBLISHED_CTE . \sprintf(
                <<<'SQL'
                    , organization_stats AS (
                        SELECT
                            organization_uuid,
                            COUNT(*) AS published,
                            COUNT(*) FILTER (WHERE source = :dialogSource AND %s) AS published_in_period,
                            MAX(published_at) AS last_published_at
                        FROM published
                        GROUP BY organization_uuid
                    )
                    SELECT
                        o.name,
                        o.code_type,
                        (SELECT COUNT(*) FROM organizations_users ou WHERE ou.organization_uuid = o.uuid) AS users,
                        s.published,
                        s.published_in_period,
                        s.last_published_at
                    FROM organization_stats s
                    INNER JOIN organization o ON o.uuid = s.organization_uuid
                    ORDER BY s.published DESC, o.name
                    LIMIT :limit
                    SQL,
                $this->inPeriod('published_at'),
            ),
            [
                ...$this->publishedParameters(),
                ...$this->periodParameters($since, $until),
                'dialogSource' => RegulationOrderRecordSourceEnum::DIALOG->value,
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'name' => $row['name'],
            'codeType' => $row['code_type'],
            'users' => (int) $row['users'],
            'published' => (int) $row['published'],
            'publishedInPeriod' => (int) $row['published_in_period'],
            'lastPublishedAt' => new \DateTimeImmutable($row['last_published_at']),
        ], $rows);
    }

    public function countUsers(\DateTimeInterface $now): array
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT
                    COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE last_active_at >= CAST(:now AS TIMESTAMPTZ) - INTERVAL '7 days') AS active_last_7_days,
                    COUNT(*) FILTER (WHERE last_active_at >= CAST(:now AS TIMESTAMPTZ) - INTERVAL '30 days') AS active_last_30_days,
                    COUNT(*) FILTER (WHERE last_active_at >= CAST(:now AS TIMESTAMPTZ) - INTERVAL '90 days') AS active_last_90_days
                FROM "user"
                SQL,
            ['now' => $now->format(\DateTimeInterface::ATOM)],
        );

        return [
            'total' => (int) $row['total'],
            'activeLast7Days' => (int) $row['active_last_7_days'],
            'activeLast30Days' => (int) $row['active_last_30_days'],
            'activeLast90Days' => (int) $row['active_last_90_days'],
        ];
    }

    public function countApiUsageByType(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        return $this->countByItem(
            <<<'SQL'
                SELECT type AS item, SUM(count) AS count
                FROM api_usage_daily
                WHERE day BETWEEN CAST(:since AS DATE) AND CAST(:until AS DATE)
                GROUP BY 1
                ORDER BY 2 DESC, 1
                SQL,
            $this->dayParameters($since, $until),
        );
    }

    private function inPeriod(string $column): string
    {
        return \sprintf(self::IN_PERIOD, $column);
    }

    /**
     * Paramètres de la condition IN_PERIOD.
     */
    private function periodParameters(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        return [...$this->dayParameters($since, $until), 'timezone' => $this->clientTimezone];
    }

    /**
     * Premier et dernier jour de la période, dans le fuseau de l'utilisateur (« 2026-12-31 »).
     */
    private function dayParameters(\DateTimeInterface $since, \DateTimeInterface $until): array
    {
        return [
            'since' => $this->inClientTimezone($since)->format('Y-m-d'),
            'until' => $this->inClientTimezone($until)->format('Y-m-d'),
        ];
    }

    private function publishedParameters(): array
    {
        return [
            'publishAction' => ActionTypeEnum::PUBLISH->value,
            'published' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'dialogOrgId' => $this->dialogOrgId,
        ];
    }

    /**
     * Cumul en fin de mois, arrêté au jour `$until` pour le dernier. `$elements` est une requête qui
     * renvoie une ligne par élément à compter, avec sa date (`date`) et sa série (`series`).
     *
     * Les mois sont ceux du fuseau de l'utilisateur : la date du jour arrive dans ce fuseau, et minuit
     * à Paris tombe la veille en UTC. Comparer directement des instants décalerait tous les mois d'un cran.
     *
     * @return array<string, array<string, int>>
     */
    private function cumulateByMonth(
        string $elements,
        array $params,
        \DateTimeInterface $since,
        \DateTimeInterface $until,
    ): array {
        $sql = \sprintf(
            <<<'SQL'
                SELECT TO_CHAR(m.month, 'YYYY-MM') AS month, e.series, COUNT(*) AS count
                FROM generate_series(CAST(:since AS TIMESTAMP), CAST(:until AS TIMESTAMP), INTERVAL '1 month') AS m(month)
                INNER JOIN (%s) e
                    ON e.date AT TIME ZONE :timezone < LEAST(m.month + INTERVAL '1 month', CAST(:until AS TIMESTAMP) + INTERVAL '1 day')
                GROUP BY 1, 2
                ORDER BY 1, 2
                SQL,
            $elements,
        );

        return $this->groupByMonth($this->connection->fetchAllAssociative($sql, [
            ...$params,
            'since' => $this->firstDayOfMonth($since),
            'until' => $this->inClientTimezone($until)->format('Y-m-d'),
            'timezone' => $this->clientTimezone,
        ]));
    }

    private function inClientTimezone(\DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone($this->clientTimezone));
    }

    /**
     * Premier jour du mois de `$date`, dans le fuseau de l'utilisateur (« 2026-12-01 »).
     */
    private function firstDayOfMonth(\DateTimeInterface $date): string
    {
        return $this->inClientTimezone($date)->format('Y-m-01');
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function groupByMonth(array $rows): array
    {
        $months = [];

        foreach ($rows as $row) {
            $months[$row['month']][$row['series']] = (int) $row['count'];
        }

        return $months;
    }

    /**
     * @return array<string, int>
     */
    private function countByItem(string $sql, array $params): array
    {
        $counts = [];

        foreach ($this->connection->fetchAllAssociative($sql, $params) as $row) {
            $counts[$row['item']] = (int) $row['count'];
        }

        return $counts;
    }
}
