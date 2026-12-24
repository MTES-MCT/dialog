<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Map\Fragment;

use App\Domain\Regulation\Enum\MeasureTypeEnum;
use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Infrastructure\Persistence\Doctrine\Fixtures\LocationFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MapDataControllerTest extends AbstractWebTestCase
{
    public function testDefaultFilters(): void
    {
        $client = static::createClient();
        $client->request('GET', '/carte/data.geojson');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $jsonData = $client->getResponse()->getContent();
        $dataArray = json_decode($jsonData, true);

        $this->assertCount(3, $dataArray['features']);
        $locationUuids = array_map(fn ($f) => $f['properties']['location_uuid'], $dataArray['features']);
        // Toutes les localisations des arrêtés de test publiés avec des mesures actives à la date 'now' définie par DateUtilsMock
        // L'ordre peut varier donc on teste par présence et non en comparant la liste exacte
        $this->assertContains(LocationFixture::UUID_CIFS_NAMED_STREET, $locationUuids);
        $this->assertContains(LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD, $locationUuids);
        $this->assertContains(LocationFixture::UUID_LITTERALIS, $locationUuids);
    }

    public function testCollectivityFilter(): void
    {
        $client = static::createClient();
        $client->request('GET', '/carte/data.geojson?collectivityType=commune&collectivityCode=93070');

        $this->assertResponseStatusCodeSame(200);
        $locationUuids = array_map(
            fn ($f) => $f['properties']['location_uuid'],
            json_decode($client->getResponse()->getContent(), true)['features'],
        );
        // Seules les localisations qui intersectent le contour de la commune sont retenues.
        $this->assertEqualsCanonicalizing([
            LocationFixture::UUID_CIFS_NAMED_STREET,
            LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
        ], $locationUuids);

        // Une collectivité mal formée est ignorée.
        $client->request('GET', '/carte/data.geojson?collectivityType=commune&collectivityCode=invalid');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(3, json_decode($client->getResponse()->getContent(), true)['features']);
    }

    public function testMeasureTypesFilter(): void
    {
        $client = static::createClient();
        // On affiche les poids-lourds pour tester le filtre de type de mesure indépendamment du filtre véhicules.
        $client->request('GET', '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&map_filter_form[displayPermanentRegulations]=yes&map_filter_form[displayTemporaryRegulations]=yes&map_filter_form[displayHeavyGoodsVehicles]=yes');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $jsonData = $client->getResponse()->getContent();
        $dataArray = json_decode($jsonData, true);

        $this->assertCount(8, $dataArray['features']);

        foreach ($dataArray['features'] as $feature) {
            $this->assertSame(MeasureTypeEnum::NO_ENTRY->value, $feature['properties']['measure_type']);
        }
    }

    public function testHeavyGoodsVehiclesFilter(): void
    {
        $baseUrl = '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&map_filter_form[displayPermanentRegulations]=yes&map_filter_form[displayTemporaryRegulations]=yes';

        // Par défaut (toggle désactivé), les restrictions poids-lourds (publishedMeasure) sont masquées.
        $client = static::createClient();
        $client->request('GET', $baseUrl);
        $this->assertResponseStatusCodeSame(200);
        $hiddenUuids = array_map(
            fn ($f) => $f['properties']['location_uuid'],
            json_decode($client->getResponse()->getContent(), true)['features'],
        );
        $this->assertNotContains(LocationFixture::UUID_PUBLISHED, $hiddenUuids);
        $this->assertNotContains(LocationFixture::UUID_PUBLISHED2, $hiddenUuids);

        // Toggle activé : les restrictions poids-lourds réapparaissent.
        $client->request('GET', $baseUrl . '&map_filter_form[displayHeavyGoodsVehicles]=yes');
        $this->assertResponseStatusCodeSame(200);
        $shownUuids = array_map(
            fn ($f) => $f['properties']['location_uuid'],
            json_decode($client->getResponse()->getContent(), true)['features'],
        );
        $this->assertContains(LocationFixture::UUID_PUBLISHED, $shownUuids);
        $this->assertContains(LocationFixture::UUID_PUBLISHED2, $shownUuids);
    }

    public function testRegulationTypeFilterNone(): void
    {
        $client = static::createClient();
        $client->request('GET', '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $jsonData = $client->getResponse()->getContent();
        $dataArray = json_decode($jsonData, true);
        $this->assertCount(0, $dataArray['features']);
    }

    public function testRegulationTypeFilterPermanentOnly(): void
    {
        $client = static::createClient();
        $client->request('GET', '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&map_filter_form[displayPermanentRegulations]=yes');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $jsonData = $client->getResponse()->getContent();
        $dataArray = json_decode($jsonData, true);

        $this->assertCount(0, $dataArray['features']); // None published in test data
    }

    public function testRegulationTypeFilterTemporaryOnly(): void
    {
        $client = static::createClient();
        // On affiche les poids-lourds pour tester le filtre de type de réglementation indépendamment du filtre véhicules.
        $client->request('GET', '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&map_filter_form[displayTemporaryRegulations]=yes&map_filter_form[displayHeavyGoodsVehicles]=yes');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        $jsonData = $client->getResponse()->getContent();
        $dataArray = json_decode($jsonData, true);

        $this->assertCount(8, $dataArray['features']);

        foreach ($dataArray['features'] as $feature) {
            $this->assertNotSame(RegulationOrderCategoryEnum::PERMANENT_REGULATION->value, $feature['properties']['regulation_category']);
        }
    }

    public static function provideTestMeasureDatesFilterWithPublicHolidays(): array
    {
        return [
            'not-excluded' => [false, '2026-11-11', '2026-11-11', true],
            'excluded-holiday-only' => [true, '2026-11-11', '2026-11-11', false],
            'excluded-with-working-day' => [true, '2026-11-10', '2026-11-11', true],
            'excluded-start-only' => [true, '2026-11-11', null, false],
        ];
    }

    #[DataProvider('provideTestMeasureDatesFilterWithPublicHolidays')]
    public function testMeasureDatesFilterWithPublicHolidays(bool $isPublicHolidaysExcluded, string $startDate, ?string $endDate, bool $isVisible): void
    {
        $client = static::createClient();

        // cifsPeriod2 : du 10/11/2026 au 11/11/2026 (jour férié), heure de Paris
        static::getContainer()->get('doctrine.dbal.default_connection')->executeStatement(
            'UPDATE period SET start_datetime = :start, end_datetime = :end, is_public_holidays_excluded = :excluded WHERE uuid = :uuid',
            [
                'start' => '2026-11-10 00:00:00+01:00',
                'end' => '2026-11-11 23:59:00+01:00',
                'excluded' => $isPublicHolidaysExcluded ? 'true' : 'false',
                'uuid' => '0654b639-cd33-7507-8000-e2ea21673135',
            ],
        );

        $url = \sprintf(
            '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&map_filter_form[measureTypes][]=speedLimitation&map_filter_form[displayTemporaryRegulations]=yes&map_filter_form[displayHeavyGoodsVehicles]=yes&map_filter_form[startDate]=%s%s',
            $startDate,
            $endDate ? '&map_filter_form[endDate]=' . $endDate : '',
        );
        $client->request('GET', $url);

        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($client->getResponse()->getContent(), true);
        $locationUuids = array_map(fn ($feature) => $feature['properties']['location_uuid'], $data['features']);

        $this->assertSame($isVisible, \in_array(LocationFixture::UUID_CIFS_NAMED_STREET, $locationUuids, true));
    }

    public static function provideTestMeasureDatesFilter(): array
    {
        return [
            'interval-no-result' => [
                'queryString' => '&map_filter_form[startDate]=2018-12-10&map_filter_form[endDate]=2018-12-10',
                'locationUuids' => [],
            ],
            'interval-both-exact' => [
                'queryString' => '&map_filter_form[startDate]=2023-03-28&map_filter_form[endDate]=2023-03-28',
                'locationUuids' => [
                    LocationFixture::UUID_PUBLISHED,
                    LocationFixture::UUID_PUBLISHED2,
                    LocationFixture::UUID_PUBLISHED3,
                    LocationFixture::UUID_PUBLISHED4,
                ],
            ],
            // Test on cifsPeriod2 (2023-06-02 -> 2023-06-06)
            'interval-start-exact' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-01&map_filter_form[endDate]=2023-06-02',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'interval-start-cover' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-01&map_filter_form[endDate]=2023-06-03',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'interval-cover' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-01&map_filter_form[endDate]=2023-06-08',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'interval-exact' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-02&map_filter_form[endDate]=2023-06-06',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'interval-contained' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-03&map_filter_form[endDate]=2023-06-05',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'interval-end-cover' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-04&map_filter_form[endDate]=2023-06-08',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'interval-end-exact' => [
                'queryString' => '&map_filter_form[startDate]=2023-06-06&map_filter_form[endDate]=2023-06-08',
                'locationUuids' => [
                    LocationFixture::UUID_CIFS_NAMED_STREET,
                    LocationFixture::UUID_CIFS_DEPARTMENTAL_ROAD,
                ],
            ],
            'start-only' => [
                'queryString' => '&map_filter_form[startDate]=2023-11-02',
                'locationUuids' => [
                    LocationFixture::UUID_LITTERALIS,
                ],
            ],
            'end-only' => [
                'queryString' => '&map_filter_form[endDate]=2021-12-01',
                'locationUuids' => [
                    LocationFixture::UUID_OUTDATED_CIFS,
                ],
            ],
        ];
    }

    #[DataProvider('provideTestMeasureDatesFilter')]
    public function testMeasureDatesFilter(string $queryString, array $locationUuids): void
    {
        $client = static::createClient();

        // On affiche les poids-lourds pour tester le filtre de dates indépendamment du filtre véhicules.
        $url = \sprintf('/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&map_filter_form[measureTypes][]=speedLimitation&map_filter_form[displayTemporaryRegulations]=yes&map_filter_form[displayHeavyGoodsVehicles]=yes%s', $queryString);
        $client->request('GET', $url);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $data = json_decode($client->getResponse()->getContent(), true);

        $actualLocationUuids = [];

        foreach ($data['features'] as $feature) {
            $actualLocationUuids[] = $feature['properties']['location_uuid'];
        }

        $this->assertEquals($locationUuids, $actualLocationUuids);
    }
}
