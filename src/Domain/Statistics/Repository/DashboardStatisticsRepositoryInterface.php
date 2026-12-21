<?php

declare(strict_types=1);

namespace App\Domain\Statistics\Repository;

/**
 * Chiffres du tableau de bord du back-office.
 *
 * Tous les décomptes excluent l'organisation DiaLog. Les répartitions sont
 * des tableaux « valeur => nombre », triés par nombre décroissant.
 *
 * Une période va du jour $since au jour $until, tous deux inclus, dans le fuseau de l'utilisateur.
 * Les décomptes d'arrêtés publiés sur une période ne portent que sur ceux saisis dans DiaLog : recréés
 * à chaque import, les arrêtés importés portent la date du dernier import et non celle de leur publication.
 */
interface DashboardStatisticsRepositoryInterface
{
    /**
     * @return array{published: int, permanent: int, inForce: int, drafts: int}
     */
    public function countRegulationOrders(\DateTimeInterface $now): array;

    /**
     * Arrêtés saisis dans DiaLog et publiés sur la période, par mois (non cumulés).
     *
     * @return array<string, array{temporary: int, permanent: int}> Indexé par mois (« 2026-12 »)
     */
    public function countPublicationsByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array;

    /**
     * Les deux évolutions ci-dessous donnent un cumul en fin de mois (au jour $until pour le dernier),
     * du mois de $since à celui de $until, indexé par mois (« 2026-12 ») puis par série.
     * Un mois ou une série sans élément est absent.
     *
     * @return array<string, array{total: int}>
     */
    public function countOrganizationsByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array;

    /**
     * @return array<string, array{total: int}>
     */
    public function countUsersByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array;

    /**
     * Organisations et utilisateurs inscrits sur la période.
     *
     * @return array{organizations: int, users: int}
     */
    public function countRegistrations(\DateTimeInterface $since, \DateTimeInterface $until): array;

    /**
     * Appels réussis sur la période, par mois (non cumulés) puis par type (« datex », « cifs », « web »).
     *
     * @return array<string, array<string, int>>
     */
    public function countApiUsageByMonth(\DateTimeInterface $since, \DateTimeInterface $until): array;

    /**
     * @return array<string, int>
     */
    public function countPublishedRegulationOrdersBySubject(): array;

    /**
     * @return array<string, int>
     */
    public function countPublishedRegulationOrdersBySource(): array;

    /**
     * @return array<string, int>
     */
    public function countMeasuresByType(): array;

    /**
     * @return array<string, int>
     */
    public function countLocationsByRoadType(): array;

    /**
     * Une restriction qui vise plusieurs types de véhicules compte une fois pour chacun.
     *
     * @return array<string, int>
     */
    public function countMeasuresByVehicleType(): array;

    /**
     * Restrictions visant les poids lourds, par poids maximum autorisé en tonnes (« 3.5 », « 19 »…).
     * La clé « unknown » regroupe celles dont le poids n'est pas renseigné.
     *
     * @return array<string|int, int>
     */
    public function countHeavyGoodsMeasuresByMaxWeight(): array;

    /**
     * @return array{total: int, withRegulationOrder: int, withPublishedRegulationOrder: int, active: int}
     */
    public function countOrganizations(\DateTimeInterface $now): array;

    /**
     * @return array<string, int>
     */
    public function countOrganizationsByCodeType(): array;

    /**
     * Classées par nombre total d'arrêtés publiés. « publishedInPeriod » compte ceux saisis dans DiaLog
     * et publiés sur la période.
     *
     * @return array<array{name: string, codeType: ?string, users: int, published: int, publishedInPeriod: int, lastPublishedAt: \DateTimeImmutable}>
     */
    public function findMostActiveOrganizations(\DateTimeInterface $since, \DateTimeInterface $until, int $limit): array;

    /**
     * Un utilisateur est actif s'il a créé au moins un arrêté sur la période (même définition que la page
     * de statistiques) : sa date de dernière activité n'est mise à jour qu'à la création d'un arrêté dans
     * l'interface, pas par les intégrations automatiques.
     *
     * @return array{total: int, activeLast7Days: int, activeLast30Days: int, activeLast90Days: int}
     */
    public function countUsers(\DateTimeInterface $now): array;

    /**
     * Appels réussis sur la période, par type.
     *
     * @return array<string, int>
     */
    public function countApiUsageByType(\DateTimeInterface $since, \DateTimeInterface $until): array;
}
