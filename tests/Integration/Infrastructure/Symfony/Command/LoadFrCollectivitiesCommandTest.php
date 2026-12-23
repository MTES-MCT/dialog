<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Symfony\Command;

use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;
use App\Infrastructure\Data\Collectivity\GeoJsonFeatureStreamReader;
use App\Infrastructure\Symfony\Command\LoadFrCollectivitiesCommand;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class LoadFrCollectivitiesCommandTest extends KernelTestCase
{
    private CollectivityRepositoryInterface $collectivityRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->collectivityRepository = static::getContainer()->get(CollectivityRepositoryInterface::class);
    }

    private function createCommandTester(array &$requestedUrls): CommandTester
    {
        $geojson = json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => ['code' => '200054781', 'nom' => 'Métropole du Grand Paris'],
                    'geometry' => ['type' => 'Polygon', 'coordinates' => [[[2.2, 48.8], [2.5, 48.8], [2.5, 49.0], [2.2, 49.0], [2.2, 48.8]]]],
                ],
                [
                    'type' => 'Feature',
                    'properties' => ['code' => '200058519', 'nom' => 'Invalid geometry'],
                    // Polygone auto-intersecté (« nœud papillon ») : rendu valide à l'import.
                    'geometry' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]],
                ],
            ],
        ]);

        $httpClient = new MockHttpClient(static function (string $method, string $url) use ($geojson, &$requestedUrls): MockResponse {
            $requestedUrls[] = $url;

            return new MockResponse(gzencode($geojson));
        });

        return new CommandTester(new LoadFrCollectivitiesCommand($httpClient, $this->collectivityRepository, new GeoJsonFeatureStreamReader()));
    }

    public function testImportsGivenType(): void
    {
        $requestedUrls = [];
        $commandTester = $this->createCommandTester($requestedUrls);

        $commandTester->execute(['--type' => ['epci']]);

        $commandTester->assertCommandIsSuccessful();
        $this->assertSame([LoadFrCollectivitiesCommand::BASE_URL . '/epci-50m.geojson.gz'], $requestedUrls);
        $this->assertStringContainsString('Imported 2 collectivities of type "epci".', $commandTester->getDisplay());

        $grandParis = new CollectivityIdentifier(CollectivityTypeEnum::EPCI, '200054781');
        $this->assertSame('Métropole du Grand Paris', $this->collectivityRepository->findName($grandParis));
        $bbox = $this->collectivityRepository->findMapBbox($grandParis);
        $this->assertEqualsWithDelta(2.2, $bbox->minLon, 0.0001);
        $this->assertEqualsWithDelta(49.0, $bbox->maxLat, 0.0001);
        $this->assertSame('Invalid geometry', $this->collectivityRepository->findName(new CollectivityIdentifier(CollectivityTypeEnum::EPCI, '200058519')));

        // Les autres types ne sont pas modifiés.
        $this->assertSame('Seine-Saint-Denis', $this->collectivityRepository->findName(new CollectivityIdentifier(CollectivityTypeEnum::DEPARTEMENT, '93')));
    }

    public function testIfEmptyOnlyImportsMissingTypes(): void
    {
        $requestedUrls = [];
        $commandTester = $this->createCommandTester($requestedUrls);

        $commandTester->execute(['--if-empty' => true]);

        $commandTester->assertCommandIsSuccessful();
        // Les fixtures contiennent régions, départements et communes, mais pas d'EPCI.
        $this->assertSame([LoadFrCollectivitiesCommand::BASE_URL . '/epci-50m.geojson.gz'], $requestedUrls);
        $this->assertStringContainsString('Collectivities of type "commune" already loaded, skipping.', $commandTester->getDisplay());
        $this->assertSame('Seine-Saint-Denis', $this->collectivityRepository->findName(new CollectivityIdentifier(CollectivityTypeEnum::DEPARTEMENT, '93')));
    }

    public function testDownloadErrorRemovesTemporaryFile(): void
    {
        $tempFilesPattern = sys_get_temp_dir() . '/fr_collectivities_*';
        $tempFilesBefore = glob($tempFilesPattern);
        $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Network failure']));
        $commandTester = new CommandTester(new LoadFrCollectivitiesCommand($httpClient, $this->collectivityRepository, new GeoJsonFeatureStreamReader()));

        try {
            $commandTester->execute(['--type' => ['epci']]);
            $this->fail('Expected a transport exception');
        } catch (TransportExceptionInterface $exception) {
            $this->assertStringContainsString('Network failure', $exception->getMessage());
        }

        $this->assertSame($tempFilesBefore, glob($tempFilesPattern));
    }

    public function testRejectsUnknownType(): void
    {
        $requestedUrls = [];
        $commandTester = $this->createCommandTester($requestedUrls);

        $this->assertSame(Command::INVALID, $commandTester->execute(['--type' => ['canton']]));
        $this->assertSame([], $requestedUrls);
    }
}
