<?php

declare(strict_types=1);

namespace App\Application\Statistics\Query;

use App\Application\DateUtilsInterface;
use App\Application\Statistics\View\DashboardStatisticsView;
use App\Domain\Statistics\Repository\DashboardStatisticsRepositoryInterface;

final readonly class GetDashboardStatisticsQueryHandler
{
    // Période par défaut, en mois
    private const NB_MONTHS = 12;
    // Au-delà, les histogrammes ne sont plus lisibles : le début de la période est avancé
    private const MAX_MONTHS = 60;
    private const NB_ORGANIZATIONS = 10;

    public function __construct(
        private DashboardStatisticsRepositoryInterface $repository,
        private DateUtilsInterface $dateUtils,
    ) {
    }

    public function __invoke(GetDashboardStatisticsQuery $query): DashboardStatisticsView
    {
        $now = $this->dateUtils->getNow();
        [$since, $until] = $this->getPeriod($query, $now);
        $regulationOrders = $this->repository->countRegulationOrders($now);
        $publications = $this->byMonth($since, $until, $this->repository->countPublicationsByMonth($since, $until));

        return new DashboardStatisticsView(
            date: $now,
            since: $since,
            until: $until,
            regulationOrders: [
                ...$regulationOrders,
                'temporary' => $regulationOrders['published'] - $regulationOrders['permanent'],
                'publishedInPeriod' => array_sum(array_map(static fn (array $month): int => array_sum($month['values']), $publications)),
            ],
            registrations: $this->repository->countRegistrations($since, $until),
            byMonth: [
                'publications' => $publications,
                'organizations' => $this->byMonth($since, $until, $this->repository->countOrganizationsByMonth($since, $until)),
                'users' => $this->byMonth($since, $until, $this->repository->countUsersByMonth($since, $until)),
                'apiUsage' => $this->byMonth($since, $until, $this->repository->countApiUsageByMonth($since, $until)),
            ],
            subjects: $this->repository->countPublishedRegulationOrdersBySubject(),
            sources: $this->repository->countPublishedRegulationOrdersBySource(),
            measureTypes: $this->repository->countMeasuresByType(),
            roadTypes: $this->repository->countLocationsByRoadType(),
            vehicleTypes: $this->repository->countMeasuresByVehicleType(),
            heavyweightMaxWeights: $this->repository->countHeavyGoodsMeasuresByMaxWeight(),
            organizations: $this->repository->countOrganizations($now),
            organizationTypes: $this->repository->countOrganizationsByCodeType(),
            mostActiveOrganizations: $this->repository->findMostActiveOrganizations($since, $until, self::NB_ORGANIZATIONS),
            users: $this->repository->countUsers($now),
            apiUsage: $this->repository->countApiUsageByType($since, $until),
        );
    }

    /**
     * Premier et dernier jour de la période, à minuit dans le fuseau de l'utilisateur.
     *
     * Par défaut : les douze derniers mois, mois en cours compris. La période ne dépasse jamais
     * la date du jour, ni MAX_MONTHS mois.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private function getPeriod(GetDashboardStatisticsQuery $query, \DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0);
        $since = $this->parseDate($query->from, $today->getTimezone());
        $until = $this->parseDate($query->to, $today->getTimezone());

        // Bornes saisies à l'envers : on les remet dans l'ordre plutôt que d'afficher une période vide
        if ($since && $until && $since > $until) {
            [$since, $until] = [$until, $since];
        }

        $until = min($until ?? $today, $today);

        if (!$since || $since > $until) {
            $since = $this->firstMonth($until, self::NB_MONTHS);
        }

        return [max($since, $this->firstMonth($until, self::MAX_MONTHS)), $until];
    }

    private function parseDate(?string $date, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        if (!$date) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        // Un 31 février serait reporté en mars sans erreur : seules les dates qui existent sont gardées
        return $parsed && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    /**
     * Premier jour du mois qui ouvre une période de `$nbMonths` mois se terminant le mois de `$until`.
     */
    private function firstMonth(\DateTimeImmutable $until, int $nbMonths): \DateTimeImmutable
    {
        // Revenir au 1er avant de reculer : un 31 ferait sauter les mois plus courts
        return $until
            ->modify('first day of this month')
            ->modify(\sprintf('-%d months', $nbMonths - 1));
    }

    /**
     * Une entrée par mois de la période, même vide : un mois absent des décomptes reste affiché à zéro.
     * « partial » signale un mois que la période ne couvre pas en entier.
     *
     * @param array<string, array<string, int>> $counts Décomptes indexés par mois (« 2026-12 ») puis par série
     */
    private function byMonth(\DateTimeImmutable $since, \DateTimeImmutable $until, array $counts): array
    {
        $months = [];
        $firstMonth = $since->format('Y-m');
        $lastMonth = $until->format('Y-m');

        for ($date = $since->modify('first day of this month'); $date->format('Y-m') <= $lastMonth; $date = $date->modify('+1 month')) {
            $month = $date->format('Y-m');
            $months[] = [
                'month' => $month,
                'values' => $counts[$month] ?? [],
                'partial' => ($month === $firstMonth && '01' !== $since->format('d'))
                    || ($month === $lastMonth && $until->format('d') !== $until->format('t')),
            ];
        }

        return $months;
    }
}
