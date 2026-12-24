<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository\Country\France;

use App\Application\Organization\View\MapBboxView;
use App\Domain\Country\France\Collectivity;
use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;

final class CollectivityRepository extends ServiceEntityRepository implements CollectivityRepositoryInterface
{
    private const INSERT_BATCH_SIZE = 200;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Collectivity::class);
    }

    public function findName(CollectivityIdentifier $identifier): ?string
    {
        $name = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT name FROM fr_collectivity WHERE type = :type AND code = :code',
            ['type' => $identifier->type->value, 'code' => $identifier->code],
        );

        return $name === false ? null : $name;
    }

    public function findMapBbox(CollectivityIdentifier $identifier): ?MapBboxView
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT
                ST_XMin(env) AS min_lon,
                ST_YMin(env) AS min_lat,
                ST_XMax(env) AS max_lon,
                ST_YMax(env) AS max_lat
            FROM (
                SELECT ST_Envelope(geometry) AS env
                FROM fr_collectivity
                WHERE type = :type AND code = :code
                AND NOT ST_IsEmpty(geometry)
            ) AS t',
            ['type' => $identifier->type->value, 'code' => $identifier->code],
        );

        if (!$row || $row['min_lon'] === null) {
            return null;
        }

        return new MapBboxView(
            minLon: (float) $row['min_lon'],
            minLat: (float) $row['min_lat'],
            maxLon: (float) $row['max_lon'],
            maxLat: (float) $row['max_lat'],
        );
    }

    public function countByType(CollectivityTypeEnum $type): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM fr_collectivity WHERE type = :type',
            ['type' => $type->value],
        );
    }

    public function findAllByType(CollectivityTypeEnum $type): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT code, name FROM fr_collectivity WHERE type = :type ORDER BY code',
            ['type' => $type->value],
        );
    }

    public function replaceAllFromGeoJSONFeatures(CollectivityTypeEnum $type, iterable $features): int
    {
        $connection = $this->getEntityManager()->getConnection();

        return $connection->transactional(static function (Connection $connection) use ($type, $features): int {
            $connection->executeStatement('DELETE FROM fr_collectivity WHERE type = :type', ['type' => $type->value]);

            $count = 0;
            $batch = [];

            foreach ($features as $feature) {
                $batch[] = $feature;

                if (\count($batch) === self::INSERT_BATCH_SIZE) {
                    $count += self::insertBatch($connection, $type, $batch);
                    $batch = [];
                }
            }

            if ($batch) {
                $count += self::insertBatch($connection, $type, $batch);
            }

            return $count;
        });
    }

    /**
     * @param string[] $features
     */
    private static function insertBatch(Connection $connection, CollectivityTypeEnum $type, array $features): int
    {
        return (int) $connection->executeStatement(
            'INSERT INTO fr_collectivity (type, code, name, geometry)
            SELECT
                :type,
                f -> \'properties\' ->> \'code\',
                f -> \'properties\' ->> \'nom\',
                ST_SetSRID(ST_MakeValid(ST_GeomFromGeoJSON(f ->> \'geometry\')), 4326)
            FROM jsonb_array_elements((:features)::jsonb) AS f
            WHERE jsonb_typeof(f -> \'geometry\') = \'object\'
            AND f -> \'properties\' ->> \'code\' IS NOT NULL
            AND f -> \'properties\' ->> \'nom\' IS NOT NULL
            ON CONFLICT (type, code) DO NOTHING',
            ['type' => $type->value, 'features' => '[' . implode(',', $features) . ']'],
        );
    }
}
