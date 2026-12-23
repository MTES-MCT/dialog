<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Map\Fragment;

use App\Infrastructure\Persistence\Doctrine\Fixtures\LocationFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\RegulationOrderRecordFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class MapZonesDataControllerTest extends AbstractWebTestCase
{
    // Filtres couvrant la période des mesures « ville entière » et « zone » des fixtures (juin 2020)
    private const FILTERS = 'map_filter_form[displayTemporaryRegulations]=yes'
        . '&map_filter_form[displayPermanentRegulations]=yes'
        . '&map_filter_form[startDate]=2020-06-01'
        . '&map_filter_form[endDate]=2020-06-30';

    private const ZONES_QUERY = '/carte/zones.geojson?map_filter_form[displayZfe]=yes&' . self::FILTERS;

    /**
     * Aucune fixture n'est une ZFE : l'arrêté qui porte une mesure « ville entière » et une mesure
     * « zone » le devient le temps du test (la transaction est annulée à la fin).
     */
    private function makeFixtureRegulationZfe(KernelBrowser $client, string $status): void
    {
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement(
            'UPDATE regulation_order SET subject = :subject WHERE identifier = :identifier',
            ['subject' => 'zfe', 'identifier' => 'F2024/RAWGEOJSON'],
        );
        $connection->executeStatement(
            'UPDATE regulation_order_record SET status = :status WHERE uuid = :uuid',
            ['status' => $status, 'uuid' => RegulationOrderRecordFixture::UUID_RAWGEOJSON],
        );
    }

    /**
     * @return array<string, array<string, mixed>> entités GeoJSON indexées par UUID de localisation
     */
    private function getFeatures(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame('FeatureCollection', $data['type']);

        $features = [];

        foreach ($data['features'] as $feature) {
            $features[$feature['properties']['location_uuid']] = $feature;
        }

        return $features;
    }

    public function testReturnsPublishedZfePerimeters(): void
    {
        $client = static::createClient();
        $this->makeFixtureRegulationZfe($client, 'published');

        $features = $this->getFeatures($client, self::ZONES_QUERY);

        $this->assertResponseHeaderSame('Content-Type', 'application/json');
        // Données publiques servies sans session : les caches partagés peuvent les conserver
        $this->assertResponseHeaderSame('Cache-Control', 'max-age=300, public, s-maxage=300, stale-while-revalidate=300');
        $this->assertFalse($client->getResponse()->headers->has('Set-Cookie'));

        $this->assertSame([LocationFixture::UUID_WHOLE_CITY, LocationFixture::UUID_ZONE], array_keys($features));

        // Zone : le polygone dessiné par l'utilisateur, pas les rues qu'il contient
        $zone = $features[LocationFixture::UUID_ZONE];
        $this->assertSame('zfe', $zone['properties']['zone']);
        $this->assertSame(
            ['type' => 'Polygon', 'coordinates' => [[[2.325, 48.9125], [2.331, 48.9125], [2.331, 48.9152], [2.325, 48.9152], [2.325, 48.9125]]]],
            $zone['geometry'],
        );

        // Ville entière : une enveloppe des rues de la commune
        $wholeCity = $features[LocationFixture::UUID_WHOLE_CITY];
        $this->assertSame('zfe', $wholeCity['properties']['zone']);
        $this->assertSame('Polygon', $wholeCity['geometry']['type']);
        $longitudes = array_column($wholeCity['geometry']['coordinates'][0], 0);
        $latitudes = array_column($wholeCity['geometry']['coordinates'][0], 1);
        $this->assertEqualsWithDelta(2.3285, min($longitudes), 0.0001);
        $this->assertEqualsWithDelta(2.331, max($longitudes), 0.0001);
        $this->assertEqualsWithDelta(48.912, min($latitudes), 0.0001);
        $this->assertEqualsWithDelta(48.9142, max($latitudes), 0.0001);
    }

    public function testZfeStreetsAreNotDrawnAsTraces(): void
    {
        $tracesQuery = '/carte/data.geojson?map_filter_form[measureTypes][]=noEntry&' . self::FILTERS;

        // Tant que l'arrêté n'est pas une ZFE, ses rues font partie des tracés
        $client = static::createClient();
        $connection = $client->getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement(
            'UPDATE regulation_order_record SET status = :status WHERE uuid = :uuid',
            ['status' => 'published', 'uuid' => RegulationOrderRecordFixture::UUID_RAWGEOJSON],
        );
        $traces = $this->getFeatures($client, $tracesQuery);
        $this->assertArrayHasKey(LocationFixture::UUID_WHOLE_CITY, $traces);
        $this->assertArrayHasKey(LocationFixture::UUID_ZONE, $traces);
        $this->assertSame([], $this->getFeatures($client, self::ZONES_QUERY));

        // Devenu ZFE, il n'apparaît plus qu'en périmètres : ses rues masqueraient les autres restrictions
        $this->makeFixtureRegulationZfe($client, 'published');
        $traces = $this->getFeatures($client, $tracesQuery);
        $this->assertArrayNotHasKey(LocationFixture::UUID_WHOLE_CITY, $traces);
        $this->assertArrayNotHasKey(LocationFixture::UUID_ZONE, $traces);
        // Les tracés des autres arrêtés ne sont pas touchés, y compris ceux dont l'objet est vide
        $this->assertNotSame([], $traces);
    }

    public function testFilters(): void
    {
        $client = static::createClient();
        $this->makeFixtureRegulationZfe($client, 'published');

        // Filtre « Zones » désactivé : une case décochée est absente de l'URL
        $this->assertSame([], $this->getFeatures($client, '/carte/zones.geojson?' . self::FILTERS));

        // Hors de la période d'application
        $this->assertSame([], $this->getFeatures(
            $client,
            '/carte/zones.geojson?map_filter_form[displayZfe]=yes&map_filter_form[displayTemporaryRegulations]=yes'
            . '&map_filter_form[startDate]=2021-01-01&map_filter_form[endDate]=2021-01-31',
        ));

        // Arrêtés temporaires masqués : une ZFE est un arrêté temporaire
        $this->assertSame([], $this->getFeatures(
            $client,
            '/carte/zones.geojson?map_filter_form[displayZfe]=yes&map_filter_form[displayPermanentRegulations]=yes'
            . '&map_filter_form[startDate]=2020-06-01&map_filter_form[endDate]=2020-06-30',
        ));

        // Les périmètres ne dépendent pas des types de restriction cochés
        $this->assertCount(2, $this->getFeatures($client, self::ZONES_QUERY . '&map_filter_form[measureTypes][]=speedLimitation'));
    }

    public function testCollectivityFilter(): void
    {
        $client = static::createClient();
        $this->makeFixtureRegulationZfe($client, 'published');
        $client->getContainer()->get('doctrine.dbal.default_connection')->executeStatement(
            "INSERT INTO fr_collectivity (type, code, name, geometry)
            VALUES ('commune', '13055', 'Marseille', ST_GeomFromText('POLYGON((5.3 43.2, 5.5 43.2, 5.5 43.4, 5.3 43.4, 5.3 43.2))', 4326))",
        );

        $this->assertCount(2, $this->getFeatures($client, self::ZONES_QUERY . '&collectivityType=commune&collectivityCode=93070'));
        $this->assertSame([], $this->getFeatures($client, self::ZONES_QUERY . '&collectivityType=commune&collectivityCode=13055'));
    }

    public function testDraftsAreNotPublic(): void
    {
        $client = static::createClient();
        $this->makeFixtureRegulationZfe($client, 'draft');

        $this->assertSame([], $this->getFeatures($client, self::ZONES_QUERY));
    }
}
