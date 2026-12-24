<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine\Repository;

use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CollectivityRepositoryTest extends KernelTestCase
{
    private CollectivityRepositoryInterface $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = static::getContainer()->get(CollectivityRepositoryInterface::class);
    }

    public function testFindForUnknownCollectivity(): void
    {
        $identifier = new CollectivityIdentifier(CollectivityTypeEnum::DEPARTEMENT, '75');

        $this->assertNull($this->repository->findName($identifier));
        $this->assertNull($this->repository->findMapBbox($identifier));
    }

    public function testFindAllByType(): void
    {
        $this->assertSame(
            [['code' => '93', 'name' => 'Seine-Saint-Denis']],
            $this->repository->findAllByType(CollectivityTypeEnum::DEPARTEMENT),
        );
        $this->assertSame([], $this->repository->findAllByType(CollectivityTypeEnum::EPCI));
    }

    public function testReplaceAllFromGeoJSONFeaturesInsertsInBatches(): void
    {
        $features = (static function (): \Generator {
            // Plus d'un lot d'insertion (200), avec une entité invalide ignorée.
            for ($i = 0; $i < 250; ++$i) {
                yield json_encode([
                    'type' => 'Feature',
                    'properties' => ['code' => \sprintf('%05d', $i), 'nom' => 'Commune ' . $i],
                    'geometry' => ['type' => 'Point', 'coordinates' => [2.0, 48.0]],
                ]);
            }

            yield json_encode(['type' => 'Feature', 'properties' => ['code' => '99999', 'nom' => 'Sans géométrie'], 'geometry' => null]);
        })();

        $this->assertSame(250, $this->repository->replaceAllFromGeoJSONFeatures(CollectivityTypeEnum::COMMUNE, $features));
        $this->assertSame('Commune 249', $this->repository->findName(new CollectivityIdentifier(CollectivityTypeEnum::COMMUNE, '00249')));
        $this->assertNull($this->repository->findName(new CollectivityIdentifier(CollectivityTypeEnum::COMMUNE, '93070')));
        $this->assertNull($this->repository->findName(new CollectivityIdentifier(CollectivityTypeEnum::COMMUNE, '99999')));
    }
}
