<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Map\Fragment;

use App\Infrastructure\Persistence\Doctrine\Fixtures\LocationFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;

final class MapDraftsDataControllerTest extends AbstractWebTestCase
{
    // noEntry measures of the test drafts, over a date range covering the 2023 fixture periods.
    private const QUERY = '/carte/drafts.geojson'
        . '?map_filter_form[measureTypes][]=noEntry'
        . '&map_filter_form[displayPermanentRegulations]=yes'
        . '&map_filter_form[displayTemporaryRegulations]=yes'
        . '&map_filter_form[startDate]=2023-01-01'
        . '&map_filter_form[endDate]=2023-12-31';

    public function testAnonymousIsRedirectedToLogin(): void
    {
        // The drafts endpoint lives behind the authenticated firewall (ROLE_USER): an anonymous
        // request is redirected to the login page rather than served any (private) draft data.
        $client = static::createClient();
        $client->request('GET', self::QUERY);

        $this->assertResponseStatusCodeSame(302);
    }

    public function testOwnerSeesOwnOrganizationDrafts(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_USER_EMAIL);
        $client->request('GET', self::QUERY);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        // Private and never stored by a shared cache.
        $response = $client->getResponse();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));

        $data = json_decode($response->getContent(), true);
        $locationUuids = array_map(fn ($f) => $f['properties']['location_uuid'], $data['features']);

        // The user's own draft (seineSaintDenisOrg) is returned...
        $this->assertContains(LocationFixture::UUID_TYPICAL, $locationUuids);
        // ...while published locations are never part of the drafts layer.
        $this->assertNotContains(LocationFixture::UUID_PUBLISHED, $locationUuids);

        // Le sens n'est exposé que pour les emprises à sens unique (chevrons sur la carte)
        $directions = [];
        foreach ($data['features'] as $feature) {
            $directions[$feature['properties']['location_uuid']] = $feature['properties']['direction'] ?? null;
        }

        $this->assertSame('A_TO_B', $directions[LocationFixture::UUID_TYPICAL]);
        $this->assertNotContains('BOTH', $directions);
        $this->assertContains(null, $directions);
    }

    public function testOtherOrganizationDoesNotSeeForeignDrafts(): void
    {
        // otherOrgUser belongs to regionIdfOrg / saintOuenOrg, not to the draft's organization:
        // the seineSaintDenisOrg draft must not leak into their response.
        $client = $this->login(UserFixture::OTHER_ORG_USER_EMAIL);
        $client->request('GET', self::QUERY);

        $this->assertResponseStatusCodeSame(200);

        $data = json_decode($client->getResponse()->getContent(), true);
        $locationUuids = array_map(fn ($f) => $f['properties']['location_uuid'], $data['features']);

        $this->assertNotContains(LocationFixture::UUID_TYPICAL, $locationUuids);
    }

    public function testDraftZfeIsReturnedAsPerimeters(): void
    {
        // L'arrêté en brouillon qui porte une mesure « ville entière » et une mesure « zone »
        // devient une ZFE le temps du test (aucune fixture n'en est une).
        $client = $this->login(UserFixture::DEPARTMENT_93_USER_EMAIL);
        $client->getContainer()->get('doctrine.dbal.default_connection')->executeStatement(
            'UPDATE regulation_order SET subject = :subject WHERE identifier = :identifier',
            ['subject' => 'zfe', 'identifier' => 'F2024/RAWGEOJSON'],
        );

        $query = '/carte/drafts.geojson'
            . '?map_filter_form[measureTypes][]=noEntry'
            . '&map_filter_form[displayTemporaryRegulations]=yes'
            . '&map_filter_form[startDate]=2020-06-01'
            . '&map_filter_form[endDate]=2020-06-30';

        // Filtre « Zones » activé : un périmètre par emprise, sans tracé de rues
        $client->request('GET', $query . '&map_filter_form[displayZfe]=yes');
        $this->assertResponseStatusCodeSame(200);
        $features = [];
        foreach (json_decode($client->getResponse()->getContent(), true)['features'] as $feature) {
            $features[$feature['properties']['location_uuid']][] = $feature;
        }

        foreach ([LocationFixture::UUID_WHOLE_CITY, LocationFixture::UUID_ZONE] as $locationUuid) {
            $this->assertCount(1, $features[$locationUuid]);
            $this->assertSame('zfe', $features[$locationUuid][0]['properties']['zone']);
            $this->assertSame('Polygon', $features[$locationUuid][0]['geometry']['type']);
            // Sans type de mesure, le périmètre n'est dessiné par aucune couche de tracés
            $this->assertArrayNotHasKey('measure_type', $features[$locationUuid][0]['properties']);
        }

        // Filtre « Zones » désactivé : ni périmètres, ni rues
        $client->request('GET', $query);
        $locationUuids = array_map(
            fn (array $feature) => $feature['properties']['location_uuid'],
            json_decode($client->getResponse()->getContent(), true)['features'],
        );
        $this->assertNotContains(LocationFixture::UUID_WHOLE_CITY, $locationUuids);
        $this->assertNotContains(LocationFixture::UUID_ZONE, $locationUuids);
    }
}
