<?php

declare(strict_types=1);

namespace App\Application\Statistics\View;

final readonly class DashboardStatisticsView
{
    /**
     * @param \DateTimeImmutable                                                                                                                     $since                   Premier jour de la période filtrée
     * @param \DateTimeImmutable                                                                                                                     $until                   Dernier jour de la période filtrée
     * @param array{published: int, temporary: int, permanent: int, inForce: int, drafts: int, publishedInPeriod: int}                               $regulationOrders
     * @param array{organizations: int, users: int}                                                                                                  $registrations           Inscriptions sur la période
     * @param array<string, array<array{month: string, values: array<string, int>, partial: bool}>>                                                  $byMonth                 Un élément par mois de la période, pour chaque indicateur
     * @param array<string, int>                                                                                                                     $subjects
     * @param array<string, int>                                                                                                                     $sources
     * @param array<string, int>                                                                                                                     $measureTypes
     * @param array<string, int>                                                                                                                     $roadTypes
     * @param array<string, int>                                                                                                                     $vehicleTypes
     * @param array<string|int, int>                                                                                                                 $heavyweightMaxWeights   Par poids maximum en tonnes
     * @param array{total: int, withRegulationOrder: int, withPublishedRegulationOrder: int, active: int}                                            $organizations
     * @param array<string, int>                                                                                                                     $organizationTypes
     * @param array<array{name: string, codeType: ?string, users: int, published: int, publishedInPeriod: int, lastPublishedAt: \DateTimeImmutable}> $mostActiveOrganizations
     * @param array{total: int, activeLast7Days: int, activeLast30Days: int, activeLast90Days: int}                                                  $users
     * @param array<string, int>                                                                                                                     $apiUsage                Appels sur la période, par type
     */
    public function __construct(
        public \DateTimeImmutable $date,
        public \DateTimeImmutable $since,
        public \DateTimeImmutable $until,
        public array $regulationOrders,
        public array $registrations,
        public array $byMonth,
        public array $subjects,
        public array $sources,
        public array $measureTypes,
        public array $roadTypes,
        public array $vehicleTypes,
        public array $heavyweightMaxWeights,
        public array $organizations,
        public array $organizationTypes,
        public array $mostActiveOrganizations,
        public array $users,
        public array $apiUsage,
    ) {
    }
}
