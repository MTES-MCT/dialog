<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Repository;

use App\Domain\Statistics\Repository\DashboardStatisticsRepositoryInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DashboardStatisticsRepositoryTest extends KernelTestCase
{
    private DashboardStatisticsRepositoryInterface $repository;
    private Connection $connection;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        static::bootKernel();
        $container = static::getContainer();

        $this->repository = $container->get(DashboardStatisticsRepositoryInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->now = new \DateTimeImmutable('2023-06-09'); // Comme DateUtilsMock
    }

    public function testCountRegulationOrders(): void
    {
        // Hors organisation DiaLog : 4 arrêtés publiés (tous temporaires) et 6 brouillons.
        // Seul F/CIFS/2023 (du 2 au 10 juin 2023) est en vigueur le 9 juin 2023.
        $this->assertSame(
            ['published' => 4, 'permanent' => 0, 'inForce' => 1, 'drafts' => 6],
            $this->repository->countRegulationOrders($this->now),
        );
    }

    public function testCountPublicationsByMonth(): void
    {
        // Sans historique de publication, la date de création fait foi.
        // L'arrêté importé de Litteralis en septembre 2024 n'apparaît pas : seule la saisie dans DiaLog est datée.
        $this->assertSame(
            [
                '2021-11' => ['temporary' => 1, 'permanent' => 0],
                '2022-01' => ['temporary' => 1, 'permanent' => 0],
                '2023-09' => ['temporary' => 1, 'permanent' => 0],
            ],
            $this->repository->countPublicationsByMonth(new \DateTimeImmutable('2021-01-01'), new \DateTimeImmutable('2024-12-31')),
        );

        // Publiés le 2 novembre 2021, le 10 janvier 2022 et le 6 septembre 2023 : les deux bornes sont incluses
        $this->assertSame(
            [
                '2021-11' => ['temporary' => 1, 'permanent' => 0],
                '2022-01' => ['temporary' => 1, 'permanent' => 0],
            ],
            $this->repository->countPublicationsByMonth(new \DateTimeImmutable('2021-11-02'), new \DateTimeImmutable('2022-01-10')),
        );
        $this->assertSame(
            [],
            $this->repository->countPublicationsByMonth(new \DateTimeImmutable('2021-11-03'), new \DateTimeImmutable('2022-01-09')),
        );
        $this->assertSame(
            ['2023-09' => ['temporary' => 1, 'permanent' => 0]],
            $this->repository->countPublicationsByMonth(new \DateTimeImmutable('2023-01-01'), new \DateTimeImmutable('2023-09-06')),
        );
    }

    public function testPublicationDateComesFromHistory(): void
    {
        // FO2/2023 a été créé en janvier 2022 : son historique le dit publié en mai 2023
        $this->connection->executeStatement(
            'INSERT INTO regulation_order_history (uuid, regulation_order_uuid, user_uuid, action, date)
            SELECT gen_random_uuid(), ro.uuid, gen_random_uuid(), :action, :date
            FROM regulation_order ro
            WHERE ro.identifier = :identifier',
            ['action' => 'publish', 'date' => '2023-05-20 10:00:00', 'identifier' => 'FO2/2023'],
        );

        $this->assertSame(
            [
                '2021-11' => ['temporary' => 1, 'permanent' => 0],
                '2023-05' => ['temporary' => 1, 'permanent' => 0],
                '2023-09' => ['temporary' => 1, 'permanent' => 0],
            ],
            $this->repository->countPublicationsByMonth(new \DateTimeImmutable('2021-01-01'), new \DateTimeImmutable('2024-12-31')),
        );
    }

    public function testCountPermanentRegulationOrders(): void
    {
        // FO3/2023, permanent et commencé en mars 2023, est en vigueur dès qu'il est publié
        $this->connection->executeStatement(
            'UPDATE regulation_order_record ror
            SET status = :status
            FROM regulation_order ro
            WHERE ro.uuid = ror.regulation_order_uuid
            AND ro.identifier = :identifier',
            ['status' => 'published', 'identifier' => 'FO3/2023'],
        );

        $this->assertSame(
            ['published' => 5, 'permanent' => 1, 'inForce' => 2, 'drafts' => 5],
            $this->repository->countRegulationOrders($this->now),
        );
        $this->assertSame(
            ['2022-01' => ['temporary' => 1, 'permanent' => 1]],
            $this->repository->countPublicationsByMonth(new \DateTimeImmutable('2022-01-01'), new \DateTimeImmutable('2022-01-31')),
        );
    }

    public function testCountOrganizationsAndUsersByMonth(): void
    {
        // Seine-Saint-Denis en novembre 2022, la région en février 2023, Saint-Ouen en juin 2023
        $this->assertSame(
            [
                '2022-11' => ['total' => 1],
                '2022-12' => ['total' => 1],
                '2023-01' => ['total' => 1],
                '2023-02' => ['total' => 2],
                '2023-03' => ['total' => 2],
                '2023-04' => ['total' => 2],
                '2023-05' => ['total' => 2],
                '2023-06' => ['total' => 3],
                '2023-07' => ['total' => 3],
            ],
            $this->repository->countOrganizationsByMonth(new \DateTimeImmutable('2022-10-01'), new \DateTimeImmutable('2023-07-10')),
        );
        // Une inscription par mois de mars à juin 2024
        $this->assertSame(
            [
                '2024-03' => ['total' => 1],
                '2024-04' => ['total' => 2],
                '2024-05' => ['total' => 3],
                '2024-06' => ['total' => 4],
            ],
            $this->repository->countUsersByMonth(new \DateTimeImmutable('2024-02-01'), new \DateTimeImmutable('2024-06-30')),
        );

        // Le dernier mois s'arrête au dernier jour de la période : Saint-Ouen, inscrite le 24 juin 2023,
        // n'est comptée qu'à partir de ce jour-là
        $this->assertSame(
            ['2023-05' => ['total' => 2], '2023-06' => ['total' => 2]],
            $this->repository->countOrganizationsByMonth(new \DateTimeImmutable('2023-05-15'), new \DateTimeImmutable('2023-06-23')),
        );
        $this->assertSame(
            ['2023-06' => ['total' => 3]],
            $this->repository->countOrganizationsByMonth(new \DateTimeImmutable('2023-06-24'), new \DateTimeImmutable('2023-06-24')),
        );
    }

    public function testCountRegistrations(): void
    {
        // Organisations : Seine-Saint-Denis le 1er novembre 2022, la région le 13 février 2023, Saint-Ouen le 24 juin 2023.
        // Utilisateurs : 1er mars, 2 avril, 7 mai et 1er juin 2024.
        $this->assertSame(
            ['organizations' => 3, 'users' => 4],
            $this->repository->countRegistrations(new \DateTimeImmutable('2022-01-01'), new \DateTimeImmutable('2024-12-31')),
        );
        // Les deux bornes sont incluses
        $this->assertSame(
            ['organizations' => 2, 'users' => 0],
            $this->repository->countRegistrations(new \DateTimeImmutable('2023-02-13'), new \DateTimeImmutable('2023-06-24')),
        );
        $this->assertSame(
            ['organizations' => 0, 'users' => 2],
            $this->repository->countRegistrations(new \DateTimeImmutable('2023-06-25'), new \DateTimeImmutable('2024-04-02')),
        );
    }

    public function testMonthsFollowClientTimezone(): void
    {
        // La date du jour arrive dans le fuseau de l'utilisateur (DateUtils), ici celui des tests (UTC+1) :
        // minuit y tombe la veille en UTC. Les mois ne doivent pas se décaler d'un cran, ni le mois en cours disparaître.
        $timezone = new \DateTimeZone('Etc/GMT-1');

        $this->assertSame(
            [
                '2022-11' => ['total' => 1],
                '2022-12' => ['total' => 1],
                '2023-01' => ['total' => 1],
                '2023-02' => ['total' => 2],
            ],
            $this->repository->countOrganizationsByMonth(
                new \DateTimeImmutable('2022-11-01 00:00:00', $timezone),
                new \DateTimeImmutable('2023-02-20 09:00:00', $timezone),
            ),
        );

        // Une publication le 31 mai à 23h30 UTC compte pour juin dans le fuseau des tests (UTC+1)
        $this->connection->executeStatement(
            'INSERT INTO regulation_order_history (uuid, regulation_order_uuid, user_uuid, action, date)
            SELECT gen_random_uuid(), ro.uuid, gen_random_uuid(), :action, :date
            FROM regulation_order ro
            WHERE ro.identifier = :identifier',
            ['action' => 'publish', 'date' => '2023-05-31 23:30:00+00', 'identifier' => 'FO2/2023'],
        );

        // Elle est donc hors d'une période qui s'arrête le 31 mai, et dans celle qui commence le 1er juin
        $this->assertSame(
            [],
            $this->repository->countPublicationsByMonth(
                new \DateTimeImmutable('2023-05-01 00:00:00', $timezone),
                new \DateTimeImmutable('2023-05-31 00:00:00', $timezone),
            ),
        );
        $this->assertSame(
            ['2023-06' => ['temporary' => 1, 'permanent' => 0]],
            $this->repository->countPublicationsByMonth(
                new \DateTimeImmutable('2023-06-01 00:00:00', $timezone),
                new \DateTimeImmutable('2023-06-01 00:00:00', $timezone),
            ),
        );
    }

    public function testBreakdowns(): void
    {
        $this->assertSame(['roadMaintenance' => 4], $this->repository->countPublishedRegulationOrdersBySubject());
        $this->assertSame(['dialog' => 3, 'litteralis' => 1], $this->repository->countPublishedRegulationOrdersBySource());
        $this->assertSame(['noEntry' => 4], $this->repository->countMeasuresByType());
        $this->assertSame(
            ['lane' => 5, 'departmentalRoad' => 2, 'rawGeoJSON' => 1],
            $this->repository->countLocationsByRoadType(),
        );
        // Trois restrictions visent tous les véhicules, la quatrième vise quatre types à la fois
        $this->assertSame(
            ['all' => 3, 'critair' => 1, 'dimensions' => 1, 'hazardousMaterials' => 1, 'heavyGoodsVehicle' => 1],
            $this->repository->countMeasuresByVehicleType(),
        );
    }

    public function testEmptySubjectIsUnknown(): void
    {
        // Un objet enregistré vide ou absent est compté comme non renseigné, sans ligne à part
        $this->connection->executeStatement(
            'UPDATE regulation_order SET subject = :subject WHERE identifier = :identifier',
            ['subject' => '', 'identifier' => 'F/CIFS/2023'],
        );
        $this->connection->executeStatement(
            'UPDATE regulation_order SET subject = NULL WHERE identifier = :identifier',
            ['identifier' => 'FO2/2023'],
        );

        $this->assertSame(
            ['roadMaintenance' => 2, 'unknown' => 2],
            $this->repository->countPublishedRegulationOrdersBySubject(),
        );
    }

    public function testCountHeavyGoodsMeasuresByMaxWeight(): void
    {
        // Une seule restriction publiée vise les poids lourds, limitée à 3,5 tonnes
        $this->assertSame(['3.5' => 1], $this->repository->countHeavyGoodsMeasuresByMaxWeight());

        $this->connection->executeStatement('UPDATE vehicle_set SET heavyweight_max_weight = 19 WHERE heavyweight_max_weight = 3.5');
        $this->assertSame([19 => 1], $this->repository->countHeavyGoodsMeasuresByMaxWeight());

        // Sans poids renseigné, la restriction reste comptée, à part
        $this->connection->executeStatement('UPDATE vehicle_set SET heavyweight_max_weight = NULL WHERE heavyweight_max_weight = 19');
        $this->assertSame(['unknown' => 1], $this->repository->countHeavyGoodsMeasuresByMaxWeight());
    }

    public function testOrganizations(): void
    {
        // Saint-Ouen n'a aucun arrêté ; la région n'a rien publié depuis 2021
        $this->assertSame(
            ['total' => 3, 'withRegulationOrder' => 2, 'withPublishedRegulationOrder' => 2, 'active' => 1],
            $this->repository->countOrganizations($this->now),
        );
        $this->assertSame(
            ['departement' => 1, 'insee' => 1, 'region' => 1],
            $this->repository->countOrganizationsByCodeType(),
        );

        // Du 10 mai 2023 au 31 décembre 2024
        $since = new \DateTimeImmutable('2023-05-10');
        $until = new \DateTimeImmutable('2024-12-31');
        $organizations = $this->repository->findMostActiveOrganizations($since, $until, 10);

        $this->assertEquals(
            [
                [
                    'name' => 'Département de Seine-Saint-Denis',
                    'codeType' => 'departement',
                    'users' => 3,
                    'published' => 3,
                    // Deux arrêtés publiés sur la période, dont un importé de Litteralis qui ne compte pas
                    'publishedInPeriod' => 1,
                    'lastPublishedAt' => new \DateTimeImmutable('2024-09-05 00:00:00+00:00'),
                ],
                [
                    'name' => 'Région Ile de France',
                    'codeType' => 'region',
                    'users' => 1,
                    'published' => 1,
                    'publishedInPeriod' => 0,
                    'lastPublishedAt' => new \DateTimeImmutable('2021-11-02 00:00:00+00:00'),
                ],
            ],
            $organizations,
        );
        $this->assertCount(1, $this->repository->findMostActiveOrganizations($since, $until, 1));

        // Sur une période qui s'arrête avant le 6 septembre 2023, plus aucun arrêté saisi ne compte ;
        // le classement, lui, ne dépend pas de la période
        $organizations = $this->repository->findMostActiveOrganizations($since, new \DateTimeImmutable('2023-09-05'), 10);
        $this->assertSame(['Département de Seine-Saint-Denis', 'Région Ile de France'], array_column($organizations, 'name'));
        $this->assertSame([0, 0], array_column($organizations, 'publishedInPeriod'));
    }

    public function testCountUsers(): void
    {
        // Trois utilisateurs ont une date de dernière activité, postérieure à la date du jour des tests
        $this->assertSame(
            ['total' => 4, 'activeLast7Days' => 3, 'activeLast30Days' => 3, 'activeLast90Days' => 3],
            $this->repository->countUsers($this->now),
        );
        $this->assertSame(
            ['total' => 4, 'activeLast7Days' => 1, 'activeLast30Days' => 3, 'activeLast90Days' => 3],
            $this->repository->countUsers(new \DateTimeImmutable('2024-06-16')),
        );
    }

    public function testCountApiUsageByType(): void
    {
        // Du 10 mai au 9 juin 2023
        $since = new \DateTimeImmutable('2023-05-10');
        $this->assertSame([], $this->repository->countApiUsageByType($since, $this->now));

        $rows = [
            ['2023-06-01', 'datex', 12],
            ['2023-06-08', 'datex', 3],
            ['2023-06-05', 'cifs', 40],
            ['2023-05-10', 'web', 2],
            ['2023-05-09', 'web', 100], // Veille de la période
            ['2023-06-10', 'datex', 1000], // Lendemain de la période
        ];

        foreach ($rows as [$day, $type, $count]) {
            $this->connection->executeStatement(
                'INSERT INTO api_usage_daily (uuid, day, type, count) VALUES (gen_random_uuid(), :day, :type, :count)',
                ['day' => $day, 'type' => $type, 'count' => $count],
            );
        }

        $this->assertSame(
            ['cifs' => 40, 'datex' => 15, 'web' => 2],
            $this->repository->countApiUsageByType($since, $this->now),
        );
        // Par mois, sans cumul, sur la même période
        $this->assertSame(
            [
                '2023-05' => ['web' => 2],
                '2023-06' => ['cifs' => 40, 'datex' => 15],
            ],
            $this->repository->countApiUsageByMonth($since, $this->now),
        );
        // Les deux bornes sont incluses
        $this->assertSame(
            [
                '2023-05' => ['web' => 102],
                '2023-06' => ['cifs' => 40, 'datex' => 1015],
            ],
            $this->repository->countApiUsageByMonth(new \DateTimeImmutable('2023-05-09'), new \DateTimeImmutable('2023-06-10')),
        );
        $this->assertSame([], $this->repository->countApiUsageByMonth(new \DateTimeImmutable('2023-07-01'), new \DateTimeImmutable('2023-07-31')));
    }
}
