<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Map;

use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;

final class MapControllerTest extends AbstractWebTestCase
{
    public function testGet(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeadersWithoutFraming();
        $this->assertMetaTitle('Carte - DiaLog', $crawler);

        // Search form is present
        $this->assertNotNull($crawler->selectButton('Rechercher'));
        $this->assertNotNull($crawler->filter('#search[name=search][autocomplete=off][spellcheck=false]')->first());

        // Filters form is open by default
        $this->assertStringContainsString('fr-collapse--expanded', $crawler->filter('#map-filters-accordion')->attr('class'));

        // The map exposes an MVT tiles URL template containing literal {z}/{x}/{y} placeholders.
        $tilesUrl = $crawler->filter('d-map')->attr('tilesurl');
        $this->assertNotNull($tilesUrl);
        $this->assertStringContainsString('{z}/{x}/{y}.mvt', $tilesUrl);

        // The form's action mirrors the same template so the client can substitute placeholders.
        $action = $crawler->filter('form')->attr('action');
        $this->assertNotNull($action);
        $this->assertStringContainsString('{z}/{x}/{y}.mvt', $action);

        // No initialBbox attribute when the user is anonymous and the cache table is empty.
        $this->assertNull($crawler->filter('d-map')->attr('initialbbox'));

        // The "Statut des arrêtés" filter (drafts) and the drafts endpoint are reserved to
        // logged-in users: neither the checkboxes nor the draftsUrl attribute are rendered.
        $this->assertCount(0, $crawler->filter('[name="map_filter_form[displayDrafts]"]'));
        $this->assertNull($crawler->filter('d-map')->attr('draftsurl'));
    }

    public function testGetRestoresFiltersFromQueryString(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => [
                'displayTemporaryRegulations' => 'yes',
                'measureTypes' => ['speedLimitation'],
            ],
        ]));

        $this->assertResponseStatusCodeSame(200);

        $this->assertNull($crawler->filter('[name="map_filter_form[displayPermanentRegulations]"]')->attr('checked'));
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayTemporaryRegulations]"]')->attr('checked'));

        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[measureTypes][]"][value="speedLimitation"]')->attr('checked'));
        $this->assertNull($crawler->filter('[name="map_filter_form[measureTypes][]"][value="noEntry"]')->attr('checked'));
    }

    public function testGetShowsZfeZonesByDefault(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);

        // La carte charge les périmètres des ZFE depuis un point d'accès dédié
        $this->assertSame('/carte/zones.geojson', $crawler->filter('d-map')->attr('zonesurl'));

        // Filtre « Zones », activé par défaut
        $toggle = $crawler->filter('[name="map_filter_form[displayZfe]"]');
        $this->assertSame('checked', $toggle->attr('checked'));
        $this->assertStringContainsString('Zone à faibles émissions (ZFE)', $crawler->filter('label[for="' . $toggle->attr('id') . '"]')->text());
        $this->assertSame('1', $crawler->filter('[name="map_filter_form[zonesFilterActive]"]')->attr('value'));
    }

    public function testGetKeepsZfeZonesWhenOpeningALinkOlderThanTheZonesFilter(): void
    {
        // Un lien partagé ou intégré avant l'existence du filtre « Zones » ne le mentionne pas :
        // les ZFE doivent y rester affichées, au lieu d'être masquées par la case absente.
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => [
                'displayTemporaryRegulations' => 'yes',
                'measureTypes' => ['noEntry'],
            ],
        ]));

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayZfe]"]')->attr('checked'));
    }

    public function testGetKeepsZfeZonesHiddenWhenExplicitlyUnset(): void
    {
        // Avec le marqueur du filtre « Zones », la case absente est un choix délibéré
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => [
                'displayTemporaryRegulations' => 'yes',
                'measureTypes' => ['noEntry'],
                'zonesFilterActive' => '1',
            ],
        ]));

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($crawler->filter('[name="map_filter_form[displayZfe]"]')->attr('checked'));
    }

    public function testGetAuthenticatedRestoresPublishedWhenOpeningAnonymousLink(): void
    {
        // A link generated by an anonymous visitor carries filter params but never the
        // "Statut des arrêtés" marker. A logged-in user opening it must still see published
        // arrêtés: the "published" checkbox has to stay checked instead of being reset by the
        // absent checkbox.
        $client = $this->login();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => [
                'displayPermanentRegulations' => 'yes',
                'displayTemporaryRegulations' => 'yes',
                'measureTypes' => ['noEntry'],
            ],
        ]));

        $this->assertResponseStatusCodeSame(200);

        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayPublished]"]')->attr('checked'));
        $this->assertNull($crawler->filter('[name="map_filter_form[displayDrafts]"]')->attr('checked'));
    }

    public function testGetAuthenticatedKeepsPublishedUncheckedWhenExplicitlyUnset(): void
    {
        // When the status filter marker is present (link generated by a logged-in user) the
        // absent "published" checkbox is a deliberate choice and must be honoured.
        $client = $this->login();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => [
                'measureTypes' => ['noEntry'],
                'displayDrafts' => 'yes',
                'statusFilterActive' => '1',
            ],
        ]));

        $this->assertResponseStatusCodeSame(200);

        $this->assertNull($crawler->filter('[name="map_filter_form[displayPublished]"]')->attr('checked'));
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayDrafts]"]')->attr('checked'));
    }

    public function testGetHasNoCsrfTokenLeakingIntoTheUrl(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('[name="map_filter_form[_token]"]'));
    }

    public function testGetAuthenticatedShowsStatusFilter(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);

        // The "Statut des arrêtés" section exposes the published + drafts checkboxes...
        $this->assertCount(1, $crawler->filter('[name="map_filter_form[displayPublished]"]'));
        $this->assertCount(1, $crawler->filter('[name="map_filter_form[displayDrafts]"]'));

        // ...and the map element is given the authenticated drafts endpoint URL.
        $draftsUrl = $crawler->filter('d-map')->attr('draftsurl');
        $this->assertNotNull($draftsUrl);
        $this->assertStringContainsString('/carte/drafts.geojson', $draftsUrl);
    }

    public function testGetAuthenticatedExposesInitialBbox(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);

        // department93User belongs to seineSaintDenisOrg, which has a geometry:
        // the initial bbox JSON is rendered into the d-map element.
        $initialBbox = $crawler->filter('d-map')->attr('initialbbox');
        $this->assertNotNull($initialBbox);
        $decoded = json_decode($initialBbox, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('minLon', $decoded);
        $this->assertArrayHasKey('minLat', $decoded);
        $this->assertArrayHasKey('maxLon', $decoded);
        $this->assertArrayHasKey('maxLat', $decoded);
        $this->assertLessThan($decoded['maxLon'], $decoded['minLon']);
        $this->assertLessThan($decoded['maxLat'], $decoded['minLat']);
    }

    public function testShareButtonAndModalHiddenForAnonymousUser(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('d-map-share'));
    }

    public function testShareButtonAndModalVisibleForAuthenticatedUser(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/carte');

        $this->assertResponseStatusCodeSame(200);

        $share = $crawler->filter('d-map-share');
        $this->assertCount(1, $share);

        // Le composant connaît le paramètre et la valeur par défaut de la date de début,
        // pour ne pas figer « aujourd'hui » dans le code d'intégration.
        $this->assertSame('map_filter_form[startDate]', $share->attr('startdateparam'));
        $this->assertSame('2023-06-09', $share->attr('defaultstartdate'));

        // The organization select must contain the user's organizations.
        $options = $crawler->filter('#map-share-org-select option');
        $this->assertGreaterThan(0, $options->count());

        // The link/embed tabs are present.
        $this->assertCount(1, $crawler->filter('#map-share-tab-link'));
        $this->assertCount(1, $crawler->filter('#map-share-tab-embed'));
    }

    public function testShareModalTargetsCityWhenInseeIsGiven(): void
    {
        $client = $this->login();

        // Avec un code INSEE dans l'URL, la carte intégrée sera centrée sur la commune (prioritaire
        // côté serveur) : le choix d'une organisation n'est pas proposé et le code INSEE est annoncé.
        $crawler = $client->request('GET', '/carte?insee=93070');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('#map-share-org-select'));
        $this->assertStringContainsString('code INSEE est 93070', $crawler->filter('#map-share-tab-embed-panel')->text());

        // Un code mal formé est ignoré : le choix d'organisation est proposé comme d'habitude.
        $crawler = $client->request('GET', '/carte?insee=not-a-code');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(1, $crawler->filter('#map-share-org-select'));
        $this->assertStringNotContainsString('code INSEE', $crawler->filter('#map-share-tab-embed-panel')->text());
    }

    public function testShareModalTargetsCollectivityWhenGiven(): void
    {
        $client = $this->login();

        $crawler = $client->request('GET', '/carte?collectivityType=departement&collectivityCode=93');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('#map-share-org-select'));
        $this->assertStringContainsString('« Seine-Saint-Denis » (département 93', $crawler->filter('#map-share-tab-embed-panel')->text());

        // Une collectivité inconnue est ignorée.
        $crawler = $client->request('GET', '/carte?collectivityType=departement&collectivityCode=75');
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(1, $crawler->filter('#map-share-org-select'));
    }

    public function testGetWithOrganizationUuidUsesOrganizationBbox(): void
    {
        $client = static::createClient();
        // seineSaintDenisOrg has a geometry — use its UUID directly (no login needed).
        $crawler = $client->request('GET', '/carte?organizationUuid=8f9164ed-dc0f-4c98-ac18-2f590a1cfd22');

        $this->assertResponseStatusCodeSame(200);

        $initialBbox = $crawler->filter('d-map')->attr('initialbbox');
        $this->assertNotNull($initialBbox);
        $decoded = json_decode($initialBbox, true);
        // Seine-Saint-Denis bbox: lon ~[2.28, 2.60], lat ~[48.80, 49.01].
        $this->assertGreaterThan(2.0, $decoded['minLon']);
        $this->assertLessThan(3.0, $decoded['maxLon']);
        $this->assertGreaterThan(48.0, $decoded['minLat']);
        $this->assertLessThan(49.5, $decoded['maxLat']);
    }

    public function testGetWithUnknownOrganizationUuidReturnsNoBbox(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?organizationUuid=00000000-0000-0000-0000-000000000000');

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($crawler->filter('d-map')->attr('initialbbox'));
    }

    public function testGetWithRegulationOrderRecordUuidUsesRestrictionsBbox(): void
    {
        $client = static::createClient();
        // The "typical" regulation order record has geolocated restrictions in Paris
        // (lon ~2.34, lat ~48.90) — the map zooms onto their overall extent.
        $crawler = $client->request('GET', '/carte?regulationOrderRecordUuid=e413a47e-5928-4353-a8b2-8b7dda27f9a5');

        $this->assertResponseStatusCodeSame(200);

        $initialBbox = $crawler->filter('d-map')->attr('initialbbox');
        $this->assertNotNull($initialBbox);
        $decoded = json_decode($initialBbox, true);
        $this->assertLessThan($decoded['maxLon'], $decoded['minLon']);
        $this->assertLessThan($decoded['maxLat'], $decoded['minLat']);
        $this->assertGreaterThan(2.0, $decoded['minLon']);
        $this->assertLessThan(3.0, $decoded['maxLon']);
        $this->assertGreaterThan(48.0, $decoded['minLat']);
        $this->assertLessThan(49.5, $decoded['maxLat']);
    }

    public function testGetWithUnknownRegulationOrderRecordUuidReturnsNoBbox(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?regulationOrderRecordUuid=00000000-0000-0000-0000-000000000000');

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($crawler->filter('d-map')->attr('initialbbox'));
    }

    public function testGetWithInseeUsesCityBbox(): void
    {
        $client = static::createClient();
        // Saint-Ouen (93070) : emprise de ses voies nommées dans BD TOPO, lon ~[2.31, 2.35], lat ~[48.90, 48.92].
        $crawler = $client->request('GET', '/carte?insee=93070');

        $this->assertResponseStatusCodeSame(200);

        $initialBbox = $crawler->filter('d-map')->attr('initialbbox');
        $this->assertNotNull($initialBbox);
        $decoded = json_decode($initialBbox, true);
        $this->assertGreaterThan(2.30, $decoded['minLon']);
        $this->assertLessThan(2.36, $decoded['maxLon']);
        $this->assertGreaterThan(48.89, $decoded['minLat']);
        $this->assertLessThan(48.93, $decoded['maxLat']);
        $this->assertLessThan($decoded['maxLon'], $decoded['minLon']);
        $this->assertLessThan($decoded['maxLat'], $decoded['minLat']);
    }

    public function testGetWithInseeTakesPrecedenceOverOrganizationUuid(): void
    {
        $client = static::createClient();
        // Une commune est plus précise qu'une organisation : la carte zoome sur Saint-Ouen,
        // pas sur toute la Seine-Saint-Denis (dont l'emprise s'étend jusqu'à lon ~2.60).
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'organizationUuid' => '8f9164ed-dc0f-4c98-ac18-2f590a1cfd22',
            'insee' => '93070',
        ]));

        $this->assertResponseStatusCodeSame(200);

        $decoded = json_decode($crawler->filter('d-map')->attr('initialbbox'), true);
        $this->assertLessThan(2.36, $decoded['maxLon']);
    }

    public function testGetWithInseeOfParisUsesArrondissementsBbox(): void
    {
        $client = static::createClient();
        // BD TOPO ne connaît que les arrondissements de Paris : le code de la commune (75056)
        // zoome sur leur emprise réunie, lon ~[2.22, 2.47], lat ~[48.81, 48.91].
        $crawler = $client->request('GET', '/carte?insee=75056');

        $this->assertResponseStatusCodeSame(200);

        $decoded = json_decode($crawler->filter('d-map')->attr('initialbbox'), true);
        $this->assertGreaterThan(2.2, $decoded['minLon']);
        $this->assertLessThan(2.5, $decoded['maxLon']);
        $this->assertGreaterThan(48.8, $decoded['minLat']);
        $this->assertLessThan(48.95, $decoded['maxLat']);
    }

    public function testGetWithCollectivityFiltersTilesAndUsesCollectivityBbox(): void
    {
        $client = static::createClient();
        // La collectivité prime sur le code INSEE et l'organisation.
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'organizationUuid' => '8f9164ed-dc0f-4c98-ac18-2f590a1cfd22',
            'insee' => '93070',
            'collectivityType' => 'region',
            'collectivityCode' => '11',
        ]));

        $this->assertResponseStatusCodeSame(200);

        $decoded = json_decode($crawler->filter('d-map')->attr('initialbbox'), true);
        // Île-de-France : lon ~[1.45, 3.56], lat ~[48.12, 49.24].
        $this->assertLessThan(1.5, $decoded['minLon']);
        $this->assertGreaterThan(3.5, $decoded['maxLon']);

        $this->assertStringEndsWith('{z}/{x}/{y}.mvt?collectivityType=region&collectivityCode=11', $crawler->filter('d-map')->attr('tilesurl'));
        $this->assertStringEndsWith('?collectivityType=region&collectivityCode=11', $crawler->filter('d-map-form form')->attr('action'));
    }

    public function testGetWithUnknownOrMalformedCollectivityIsIgnored(): void
    {
        $client = static::createClient();

        foreach (['collectivityType=departement&collectivityCode=75', 'collectivityType=canton&collectivityCode=93'] as $query) {
            $crawler = $client->request('GET', '/carte?' . $query);

            $this->assertResponseStatusCodeSame(200);
            $this->assertNull($crawler->filter('d-map')->attr('initialbbox'));
            $this->assertStringEndsWith('{z}/{x}/{y}.mvt', $crawler->filter('d-map')->attr('tilesurl'));
        }
    }

    public function testGetWithUnknownInseeReturnsNoBbox(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?insee=00000');

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($crawler->filter('d-map')->attr('initialbbox'));
    }

    public function testGetWithMalformedInseeIsIgnored(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?insee=not-a-code');

        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($crawler->filter('d-map')->attr('initialbbox'));
    }

    public function testGetEmbedHidesHeaderAndFooter(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?embed=1');

        $this->assertResponseStatusCodeSame(200);
        // Embed mode: neither the global header nor the footer are rendered.
        $this->assertCount(0, $crawler->filter('header.fr-header'));
        $this->assertCount(0, $crawler->filter('footer'));
        // The map itself is still rendered.
        $this->assertCount(1, $crawler->filter('d-map'));
        // The "share" button is also hidden inside the iframe.
        $this->assertCount(0, $crawler->filter('d-map-share'));
    }

    public function testGetEmbedRestoresFiltersFromQueryString(): void
    {
        // Le code d'intégration généré par le partage reprend les filtres de l'URL :
        // la carte intégrée doit les appliquer, en plus du centrage sur l'organisation.
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => [
                'displayTemporaryRegulations' => 'yes',
                'displayHeavyGoodsVehicles' => 'yes',
                'measureTypes' => ['speedLimitation'],
            ],
            'organizationUuid' => '8f9164ed-dc0f-4c98-ac18-2f590a1cfd22',
            'embed' => '1',
        ]));

        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('header.fr-header'));
        $this->assertNotNull($crawler->filter('d-map')->attr('initialbbox'));

        $this->assertNull($crawler->filter('[name="map_filter_form[displayPermanentRegulations]"]')->attr('checked'));
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayTemporaryRegulations]"]')->attr('checked'));
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayHeavyGoodsVehicles]"]')->attr('checked'));
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[measureTypes][]"][value="speedLimitation"]')->attr('checked'));
        $this->assertNull($crawler->filter('[name="map_filter_form[measureTypes][]"][value="noEntry"]')->attr('checked'));

        // Le code d'intégration ne fige pas la date de début par défaut : absente, elle vaut « aujourd'hui ».
        $this->assertSame('2023-06-09', $crawler->filter('[name="map_filter_form[startDate]"]')->attr('value'));
    }

    public function testGetEmbedWithInseeUsesCityBbox(): void
    {
        // Le code d'intégration reprend le code INSEE de l'URL : la carte intégrée est centrée sur
        // la commune, ici Saint-Ouen (93070), lon ~[2.31, 2.35], lat ~[48.90, 48.92].
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => ['displayTemporaryRegulations' => 'yes'],
            'insee' => '93070',
            'embed' => '1',
        ]));

        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('header.fr-header'));

        $decoded = json_decode($crawler->filter('d-map')->attr('initialbbox'), true);
        $this->assertGreaterThan(2.30, $decoded['minLon']);
        $this->assertLessThan(2.36, $decoded['maxLon']);
        $this->assertGreaterThan(48.89, $decoded['minLat']);
        $this->assertLessThan(48.93, $decoded['maxLat']);
        $this->assertSame('checked', $crawler->filter('[name="map_filter_form[displayTemporaryRegulations]"]')->attr('checked'));
    }

    public function testGetEmbedKeepsStartDateFromQueryString(): void
    {
        $client = static::createClient();

        // Une date de début choisie par l'utilisateur est conservée telle quelle...
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => ['measureTypes' => ['noEntry'], 'startDate' => '2023-07-14'],
            'embed' => '1',
        ]));
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('2023-07-14', $crawler->filter('[name="map_filter_form[startDate]"]')->attr('value'));

        // ...et une date volontairement vidée (transmise vide) n'est pas remplacée par aujourd'hui.
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => ['measureTypes' => ['noEntry'], 'startDate' => ''],
            'embed' => '1',
        ]));
        $this->assertResponseStatusCodeSame(200);
        $this->assertEmpty($crawler->filter('[name="map_filter_form[startDate]"]')->attr('value'));
    }

    public function testGetWithoutEmbedKeepsMissingStartDateEmpty(): void
    {
        // Hors mode intégré, un lien partagé sans date de début (date effacée) reste sans date de début.
        $client = static::createClient();
        $crawler = $client->request('GET', '/carte?' . http_build_query([
            'map_filter_form' => ['measureTypes' => ['noEntry']],
        ]));

        $this->assertResponseStatusCodeSame(200);
        $this->assertEmpty($crawler->filter('[name="map_filter_form[startDate]"]')->attr('value'));
    }
}
