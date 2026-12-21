<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Statistics\Query;

use App\Application\DateUtilsInterface;
use App\Application\Statistics\Query\GetDashboardStatisticsQuery;
use App\Application\Statistics\Query\GetDashboardStatisticsQueryHandler;
use App\Application\Statistics\View\DashboardStatisticsView;
use App\Domain\Statistics\Repository\DashboardStatisticsRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GetDashboardStatisticsQueryHandlerTest extends TestCase
{
    public function testGetStatistics(): void
    {
        // Sans filtre : les douze derniers mois, mois en cours compris, jusqu'à aujourd'hui
        $now = new \DateTimeImmutable('2026-12-18 10:30:00');
        $since = new \DateTimeImmutable('2026-01-01 00:00:00');
        $until = new \DateTimeImmutable('2026-12-18 00:00:00');
        $organizations = ['total' => 5, 'withRegulationOrder' => 4, 'withPublishedRegulationOrder' => 3, 'active' => 2];
        $mostActiveOrganizations = [[
            'name' => 'Commune de Savenay',
            'codeType' => 'insee',
            'users' => 2,
            'published' => 12,
            'publishedInPeriod' => 3,
            'lastPublishedAt' => new \DateTimeImmutable('2026-12-17'),
        ]];
        $users = ['total' => 9, 'activeLast7Days' => 2, 'activeLast30Days' => 4, 'activeLast90Days' => 6];

        $dateUtils = $this->createMock(DateUtilsInterface::class);
        $dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn($now);

        $repository = $this->createMock(DashboardStatisticsRepositoryInterface::class);
        $repository
            ->expects(self::once())
            ->method('countRegulationOrders')
            ->with($now)
            ->willReturn(['published' => 20, 'permanent' => 6, 'inForce' => 9, 'drafts' => 3]);
        $repository
            ->expects(self::once())
            ->method('countPublicationsByMonth')
            ->with($since, $until)
            ->willReturn([
                '2026-03' => ['temporary' => 5, 'permanent' => 1],
                '2026-12' => ['temporary' => 2, 'permanent' => 0],
            ]);
        $repository
            ->expects(self::once())
            ->method('countRegistrations')
            ->with($since, $until)
            ->willReturn(['organizations' => 2, 'users' => 3]);
        $repository
            ->expects(self::once())
            ->method('countOrganizationsByMonth')
            ->with($since, $until)
            ->willReturn(['2026-11' => ['total' => 4], '2026-12' => ['total' => 5]]);
        $repository
            ->expects(self::once())
            ->method('countUsersByMonth')
            ->with($since, $until)
            ->willReturn(['2026-12' => ['total' => 9]]);
        $repository
            ->expects(self::once())
            ->method('countApiUsageByMonth')
            ->with($since, $until)
            ->willReturn(['2026-11' => ['datex' => 90], '2026-12' => ['cifs' => 30, 'datex' => 120]]);
        $repository
            ->expects(self::once())
            ->method('countPublishedRegulationOrdersBySubject')
            ->willReturn(['roadMaintenance' => 15, 'event' => 5]);
        $repository
            ->expects(self::once())
            ->method('countPublishedRegulationOrdersBySource')
            ->willReturn(['dialog' => 12, 'litteralis' => 8]);
        $repository
            ->expects(self::once())
            ->method('countMeasuresByType')
            ->willReturn(['noEntry' => 18, 'speedLimitation' => 7]);
        $repository
            ->expects(self::once())
            ->method('countLocationsByRoadType')
            ->willReturn(['lane' => 30, 'departmentalRoad' => 4]);
        $repository
            ->expects(self::once())
            ->method('countMeasuresByVehicleType')
            ->willReturn(['all' => 20, 'heavyGoodsVehicle' => 5]);
        $repository
            ->expects(self::once())
            ->method('countHeavyGoodsMeasuresByMaxWeight')
            ->willReturn(['3.5' => 4, 19 => 1]);
        $repository
            ->expects(self::once())
            ->method('countOrganizations')
            ->with($now)
            ->willReturn($organizations);
        $repository
            ->expects(self::once())
            ->method('countOrganizationsByCodeType')
            ->willReturn(['insee' => 4, 'epci' => 1]);
        $repository
            ->expects(self::once())
            ->method('findMostActiveOrganizations')
            ->with($since, $until, 10)
            ->willReturn($mostActiveOrganizations);
        $repository
            ->expects(self::once())
            ->method('countUsers')
            ->with($now)
            ->willReturn($users);
        $repository
            ->expects(self::once())
            ->method('countApiUsageByType')
            ->with($since, $until)
            ->willReturn(['datex' => 120, 'cifs' => 30]);

        $handler = new GetDashboardStatisticsQueryHandler($repository, $dateUtils);

        $this->assertEquals(
            new DashboardStatisticsView(
                date: $now,
                since: $since,
                until: $until,
                // Publications sur la période : 5 + 1 + 2
                regulationOrders: ['published' => 20, 'permanent' => 6, 'inForce' => 9, 'drafts' => 3, 'temporary' => 14, 'publishedInPeriod' => 8],
                registrations: ['organizations' => 2, 'users' => 3],
                byMonth: [
                    'publications' => $this->months(['2026-03' => ['temporary' => 5, 'permanent' => 1], '2026-12' => ['temporary' => 2, 'permanent' => 0]]),
                    'organizations' => $this->months(['2026-11' => ['total' => 4], '2026-12' => ['total' => 5]]),
                    'users' => $this->months(['2026-12' => ['total' => 9]]),
                    'apiUsage' => $this->months(['2026-11' => ['datex' => 90], '2026-12' => ['cifs' => 30, 'datex' => 120]]),
                ],
                subjects: ['roadMaintenance' => 15, 'event' => 5],
                sources: ['dialog' => 12, 'litteralis' => 8],
                measureTypes: ['noEntry' => 18, 'speedLimitation' => 7],
                roadTypes: ['lane' => 30, 'departmentalRoad' => 4],
                vehicleTypes: ['all' => 20, 'heavyGoodsVehicle' => 5],
                heavyweightMaxWeights: ['3.5' => 4, 19 => 1],
                organizations: $organizations,
                organizationTypes: ['insee' => 4, 'epci' => 1],
                mostActiveOrganizations: $mostActiveOrganizations,
                users: $users,
                apiUsage: ['datex' => 120, 'cifs' => 30],
            ),
            $view = $handler(new GetDashboardStatisticsQuery()),
        );

        // Un mois sans donnée reste présent, à vide ; le mois en cours est incomplet
        $this->assertCount(12, $view->byMonth['publications']);
        $this->assertSame(['month' => '2026-01', 'values' => [], 'partial' => false], $view->byMonth['publications'][0]);
        $this->assertSame(['month' => '2026-03', 'values' => ['temporary' => 5, 'permanent' => 1], 'partial' => false], $view->byMonth['publications'][2]);
        $this->assertSame(['month' => '2026-12', 'values' => ['temporary' => 2, 'permanent' => 0], 'partial' => true], $view->byMonth['publications'][11]);
    }

    /**
     * Les douze mois de 2026, avec les valeurs données et rien pour les autres. Décembre est en cours.
     */
    private function months(array $values): array
    {
        $months = [];

        for ($month = 1; $month <= 12; ++$month) {
            $key = \sprintf('2026-%02d', $month);
            $months[] = ['month' => $key, 'values' => $values[$key] ?? [], 'partial' => 12 === $month];
        }

        return $months;
    }

    public static function providePeriods(): array
    {
        $default = ['2026-01-01', '2026-12-18', ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], ['2026-12']];

        return [
            'bornes saisies' => ['2026-03-15', '2026-06-30', '2026-12-18 10:30:00', '2026-03-15', '2026-06-30', ['2026-03', '2026-04', '2026-05', '2026-06'], ['2026-03']],
            'mois entiers' => ['2026-02-01', '2026-02-28', '2026-12-18 10:30:00', '2026-02-01', '2026-02-28', ['2026-02'], []],
            'un seul jour' => ['2026-05-10', '2026-05-10', '2026-12-18 10:30:00', '2026-05-10', '2026-05-10', ['2026-05'], ['2026-05']],
            'bornes inversées' => ['2026-06-30', '2026-03-15', '2026-12-18 10:30:00', '2026-03-15', '2026-06-30', ['2026-03', '2026-04', '2026-05', '2026-06'], ['2026-03']],
            'fin dans le futur' => ['2026-11-01', '2027-03-01', '2026-12-18 10:30:00', '2026-11-01', '2026-12-18', ['2026-11', '2026-12'], ['2026-12']],
            'début dans le futur' => ['2027-01-01', null, '2026-12-18 10:30:00', ...$default],
            'dates invalides' => ['2026-02-31', 'hier', '2026-12-18 10:30:00', ...$default],
            'chaînes vides' => ['', '', '2026-12-18 10:30:00', ...$default],
            'fin seule : douze mois avant elle' => [null, '2025-06-15', '2026-12-18 10:30:00', '2024-07-01', '2025-06-15', null, null],
            // Un 31 ne doit pas faire sauter de mois (le 31 février n'existe pas)
            'douze mois depuis un 31' => [null, null, '2026-03-31 23:00:00', '2025-04-01', '2026-03-31', ['2025-04', '2025-05', '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03'], []],
            // Soixante mois au plus : le début est avancé à janvier 2022
            'période trop longue' => ['2010-01-01', null, '2026-12-18 10:30:00', '2022-01-01', '2026-12-18', null, null],
        ];
    }

    #[DataProvider('providePeriods')]
    public function testPeriod(?string $from, ?string $to, string $now, string $since, string $until, ?array $months, ?array $partialMonths): void
    {
        $since = new \DateTimeImmutable($since);
        $until = new \DateTimeImmutable($until);

        $view = $this->handle(new GetDashboardStatisticsQuery($from, $to), new \DateTimeImmutable($now), $since, $until);

        $this->assertEquals($since, $view->since);
        $this->assertEquals($until, $view->until);

        if (null !== $months) {
            $this->assertSame($months, array_column($view->byMonth['organizations'], 'month'));
            $this->assertSame(
                $partialMonths,
                array_column(array_filter($view->byMonth['organizations'], static fn (array $month): bool => $month['partial']), 'month'),
            );
        }
    }

    public function testPeriodFollowsClientTimezone(): void
    {
        // Le 18 décembre à 0h30 à Paris, on est encore le 17 en UTC : la période s'arrête bien au 18,
        // et les dates saisies sont des jours du fuseau de l'utilisateur
        $timezone = new \DateTimeZone('Europe/Paris');
        $since = new \DateTimeImmutable('2026-12-01 00:00:00', $timezone);
        $until = new \DateTimeImmutable('2026-12-18 00:00:00', $timezone);

        $view = $this->handle(
            new GetDashboardStatisticsQuery('2026-12-01', null),
            new \DateTimeImmutable('2026-12-18 00:30:00', $timezone),
            $since,
            $until,
        );

        $this->assertSame('2026-12-01T00:00:00+01:00', $view->since->format(\DateTimeInterface::ATOM));
        $this->assertSame('2026-12-18T00:00:00+01:00', $view->until->format(\DateTimeInterface::ATOM));
    }

    /**
     * Exécute la requête en vérifiant que le dépôt reçoit bien la période attendue.
     */
    private function handle(
        GetDashboardStatisticsQuery $query,
        \DateTimeImmutable $now,
        \DateTimeImmutable $since,
        \DateTimeImmutable $until,
    ): DashboardStatisticsView {
        $dateUtils = $this->createMock(DateUtilsInterface::class);
        $dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn($now);

        $repository = $this->createMock(DashboardStatisticsRepositoryInterface::class);
        $repository
            ->method('countRegulationOrders')
            ->willReturn(['published' => 0, 'permanent' => 0, 'inForce' => 0, 'drafts' => 0]);

        foreach (['countPublicationsByMonth', 'countRegistrations', 'countOrganizationsByMonth', 'countUsersByMonth', 'countApiUsageByMonth', 'countApiUsageByType'] as $method) {
            $repository
                ->expects(self::once())
                ->method($method)
                ->with($since, $until)
                ->willReturn([]);
        }

        $repository
            ->expects(self::once())
            ->method('findMostActiveOrganizations')
            ->with($since, $until, 10)
            ->willReturn([]);

        return (new GetDashboardStatisticsQueryHandler($repository, $dateUtils))($query);
    }
}
