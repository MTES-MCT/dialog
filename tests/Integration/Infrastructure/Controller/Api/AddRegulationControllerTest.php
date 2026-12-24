<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Api;

use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class AddRegulationControllerTest extends AbstractWebTestCase
{
    public function testAddRegulation(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/publié',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'otherCategoryText' => null,
            'title' => 'Travaux de voirie rue Exemple',
            'measures' => [[
                'type' => 'speedLimitation',
                'maxSpeed' => 30,
                'createdAt' => '2025-10-09T08:00:00Z',
                'vehicleSet' => [
                    'allVehicles' => false,
                    'restrictedTypes' => ['heavyGoodsVehicle'],
                    'exemptedTypes' => ['commercial'],
                    'otherRestrictedTypeText' => 'string',
                    'otherExemptedTypeText' => 'string',
                    'heavyweightMaxWeight' => 0,
                    'maxWidth' => 0,
                    'maxLength' => 0,
                    'maxHeight' => 0,
                    'critairTypes' => ['critair2'],
                ],
                'periods' => [[
                    'startDate' => '2025-10-16T13:00:00.000Z',
                    'startTime' => '2025-10-16T13:00:00.000Z',
                    'endDate' => '2025-10-16T14:00:00.000Z',
                    'endTime' => '2025-10-16T14:00:00.000Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                    'dailyRange' => [
                        'recurrenceType' => 'everyDay',
                        'applicableDays' => ['monday'],
                    ],
                    'timeSlots' => [[
                        'startTime' => '2025-10-16T13:00:00.000Z',
                        'endTime' => '2025-10-16T14:00:00.000Z',
                    ]],
                ]],
                'locations' => [[
                    'roadType' => 'lane',
                    'namedStreet' => [
                        'cityCode' => '93070',
                        'cityLabel' => 'saint ouen sur seine',
                        'roadName' => 'rue eugène berthoud',
                        'direction' => 'BOTH',
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/json');
        $this->assertSecurityHeaders();

        $response = $client->getResponse();
        $data = json_decode($response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('uuid', $data);
        $this->assertArrayNotHasKey('rejectedLocations', $data);
    }

    public function testAddRegulationWithPartiallyRejectedLocations(): void
    {
        $client = static::createClient();
        $headers = ['HTTP_X_CLIENT_ID' => 'clientId', 'HTTP_X_CLIENT_SECRET' => 'clientSecret'];
        $validLocation = [
            'roadType' => 'lane',
            'namedStreet' => [
                'cityCode' => '93070',
                'cityLabel' => 'saint ouen sur seine',
                'roadName' => 'rue eugène berthoud',
                'direction' => 'BOTH',
            ],
        ];
        $periods = [[
            'startDate' => '2025-10-16T13:01:02.887Z',
            'recurrenceType' => 'everyDay',
            'isPermanent' => true,
        ]];

        $payload = [
            'identifier' => 'API-PARTIAL-0001',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Intégration partielle',
            'measures' => [
                [
                    'type' => 'noEntry',
                    'periods' => $periods,
                    'locations' => [
                        $validLocation,
                        // Géocodage en échec
                        [
                            'roadType' => 'lane',
                            'namedStreet' => [
                                'isEntireStreet' => true,
                                'cityCode' => '59368',
                                'cityLabel' => 'La Madeleine (59110)',
                                'roadBanId' => '12345_6789',
                                'roadName' => 'Rue inconnue',
                            ],
                        ],
                        // Valeur manquante
                        ['roadType' => 'lane'],
                    ],
                ],
                // Erreur portant sur la mesure (vitesse manquante) : toutes ses localisations sont rejetées
                [
                    'type' => 'speedLimitation',
                    'periods' => $periods,
                    'locations' => [$validLocation],
                ],
            ],
        ];

        $client->request('POST', '/api/regulations?acceptWithErrors=true', [], [], ['CONTENT_TYPE' => 'application/json'] + $headers, json_encode($payload));

        $this->assertResponseStatusCodeSame(201);
        $data = json_decode($client->getResponse()->getContent(), true);
        $rejected = $data['rejectedLocations'];
        $this->assertCount(3, $rejected);

        $this->assertSame([0, 1], [$rejected[0]['measureIndex'], $rejected[0]['locationIndex']]);
        $this->assertSame('measures[0].locations[1]', $rejected[0]['errors'][0]['propertyPath']);
        $this->assertStringStartsWith('Cette adresse n’est pas reconnue.', $rejected[0]['errors'][0]['title']);
        $this->assertSame('Rue inconnue', $rejected[0]['location']['namedStreet']['roadName']);
        $this->assertSame(['type' => 'noEntry', 'periods' => $periods], $rejected[0]['measure']);

        $this->assertSame([0, 2], [$rejected[1]['measureIndex'], $rejected[1]['locationIndex']]);
        $this->assertStringStartsWith('measures[0].locations[2]', $rejected[1]['errors'][0]['propertyPath']);
        $this->assertSame(['roadType' => 'lane'], $rejected[1]['location']);

        $this->assertSame([1, 0], [$rejected[2]['measureIndex'], $rejected[2]['locationIndex']]);
        $this->assertSame('measures[1].maxSpeed', $rejected[2]['errors'][0]['propertyPath']);

        // Seule la localisation valide de la première mesure a été intégrée, et l'arrêté est publié
        $client->request('GET', '/api/regulations/API-PARTIAL-0001', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $regulation = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame('published', $regulation['status']);
        $this->assertCount(1, $regulation['measures']);
        $this->assertSame('noEntry', $regulation['measures'][0]['type']);
        $this->assertCount(1, $regulation['measures'][0]['locations']);

        // Les rejets sont stockés et consultables par arrêté...
        $client->request('GET', '/api/regulations/API-PARTIAL-0001/rejected-locations', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $stored = json_decode($client->getResponse()->getContent(), true)['rejectedLocations'];
        $this->assertCount(3, $stored);
        $this->assertSame('API-PARTIAL-0001', $stored[0]['identifier']);
        $this->assertSame($rejected[0]['errors'], $stored[0]['errors']);
        $this->assertArrayHasKey('createdAt', $stored[0]);

        // ... et pour toute l'organisation
        $client->request('GET', '/api/rejected-locations', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $all = json_decode($client->getResponse()->getContent(), true)['rejectedLocations'];
        $this->assertCount(3, array_filter($all, static fn (array $r) => $r['identifier'] === 'API-PARTIAL-0001'));

        $client->request('GET', '/api/regulations/UNKNOWN/rejected-locations', [], [], $headers);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAddRegulationWithGeocodingOutageFailsEvenWithAcceptWithErrors(): void
    {
        $client = static::createClient();
        $headers = ['HTTP_X_CLIENT_ID' => 'clientId', 'HTTP_X_CLIENT_SECRET' => 'clientSecret'];
        $periods = [[
            'startDate' => '2025-10-16T13:01:02.887Z',
            'recurrenceType' => 'everyDay',
            'isPermanent' => true,
        ]];

        $payload = [
            'identifier' => 'API-GEOCODING-OUTAGE',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Panne du géocodeur',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => $periods,
                'locations' => [
                    [
                        'roadType' => 'lane',
                        'namedStreet' => [
                            'cityCode' => '93070',
                            'cityLabel' => 'saint ouen sur seine',
                            'roadName' => 'rue eugène berthoud',
                            'direction' => 'BOTH',
                        ],
                    ],
                    [
                        'roadType' => 'lane',
                        'namedStreet' => [
                            'cityCode' => '44195',
                            'cityLabel' => 'Savenay (44260)',
                            'roadBanId' => '44195_0137',
                            'roadName' => 'Route du Grand Brossais',
                            'fromHouseNumber' => '503', // API Adresse renvoie une erreur HTTP 503 (cf. APIAdresseMockClient)
                            'toHouseNumber' => '37bis',
                            'direction' => 'BOTH',
                        ],
                    ],
                ],
            ]],
        ];

        $client->request('POST', '/api/regulations?acceptWithErrors=true', [], [], ['CONTENT_TYPE' => 'application/json'] + $headers, json_encode($payload));

        $this->assertResponseStatusCodeSame(503);
        $this->assertResponseHeaderSame('Retry-After', '60');
        $this->assertSame([
            'status' => 503,
            'detail' => 'Le service de géolocalisation est momentanément indisponible. Veuillez réessayer dans quelques instants.',
        ], json_decode($client->getResponse()->getContent(), true));

        // Rien n'est enregistré : l'intégrateur peut renvoyer l'arrêté plus tard.
        $client->request('GET', '/api/regulations/API-GEOCODING-OUTAGE', [], [], $headers);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAddRegulationWithInvalidGeoJSONRejectsOnlyThatLocation(): void
    {
        $client = static::createClient();
        $headers = ['HTTP_X_CLIENT_ID' => 'clientId', 'HTTP_X_CLIENT_SECRET' => 'clientSecret'];
        $periods = [[
            'startDate' => '2025-10-16T13:01:02.887Z',
            'recurrenceType' => 'everyDay',
            'isPermanent' => true,
        ]];
        $rawGeoJSONLocation = static fn (string $geometry): array => [
            'roadType' => 'rawGeoJSON',
            'rawGeoJSON' => ['label' => 'Tracé libre', 'geometry' => $geometry],
        ];
        $validGeometry = '{"type":"LineString","coordinates":[[2.3477,48.9053],[2.3485,48.9049],[2.3493,48.9046]]}';

        $payload = [
            'identifier' => 'API-PARTIAL-GEOJSON',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Tracé GeoJSON invalide',
            'measures' => [
                [
                    'type' => 'noEntry',
                    'periods' => $periods,
                    'locations' => [
                        $rawGeoJSONLocation('{"type":"LineString","coordinates":"invalid"}'),
                        $rawGeoJSONLocation($validGeometry),
                    ],
                ],
                [
                    'type' => 'noEntry',
                    'periods' => $periods,
                    'locations' => [$rawGeoJSONLocation($validGeometry)],
                ],
            ],
        ];

        $client->request('POST', '/api/regulations?acceptWithErrors=true', [], [], ['CONTENT_TYPE' => 'application/json'] + $headers, json_encode($payload));

        $this->assertResponseStatusCodeSame(201);
        $rejected = json_decode($client->getResponse()->getContent(), true)['rejectedLocations'];
        $this->assertCount(1, $rejected);
        $this->assertSame([0, 0], [$rejected[0]['measureIndex'], $rejected[0]['locationIndex']]);
        $this->assertSame('measures[0].locations[0].rawGeoJSON.geometry', $rejected[0]['errors'][0]['propertyPath']);

        $client->request('GET', '/api/regulations/API-PARTIAL-GEOJSON', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $measures = json_decode($client->getResponse()->getContent(), true)['measures'];
        $this->assertCount(2, $measures);
        $this->assertCount(1, $measures[0]['locations']);
        $this->assertCount(1, $measures[1]['locations']);
    }

    public function testAddRegulationWithOneWayRawGeoJSON(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025-trace-sens',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Sens unique sur un tracé libre',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-20T13:01:02.887Z',
                    'endTime' => '2025-10-20T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                ]],
                'locations' => [[
                    'roadType' => 'rawGeoJSON',
                    'rawGeoJSON' => [
                        'label' => 'Rue des Lilas, du parking à la mairie',
                        'geometry' => '{"type":"LineString","coordinates":[[2.3477,48.9053],[2.3485,48.9049],[2.3493,48.9046]]}',
                        'direction' => 'B_TO_A',
                    ],
                ]],
            ]],
        ];

        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ];

        $client->request('POST', '/api/regulations', [], [], $headers, json_encode($payload));
        $this->assertResponseStatusCodeSame(201);

        // Le sens est restitué par l'API GET, et le tracé est conservé tel que dessiné (A = premier point)
        $client->request('GET', '/api/regulations/F2025-trace-sens', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $location = json_decode($client->getResponse()->getContent(), true)['measures'][0]['locations'][0];
        $this->assertSame('rawGeoJSON', $location['roadType']);
        $this->assertSame('B_TO_A', $location['rawGeoJSON']['direction']);
        $this->assertSame([2.3477, 48.9053], json_decode($location['geometry'], true)['coordinates'][0]);
    }

    private function oneWayPayload(string $identifier, string $direction): array
    {
        return [
            'identifier' => $identifier,
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::PERMANENT_REGULATION->value,
            'subject' => RegulationSubjectEnum::OTHER->value,
            'otherCategoryText' => 'Plan de circulation',
            'title' => 'Mise en sens unique de la rue des Lilas',
            'measures' => [[
                'type' => 'oneWay',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                ]],
                'locations' => [[
                    'roadType' => 'rawGeoJSON',
                    'rawGeoJSON' => [
                        'label' => 'Rue des Lilas, du parking à la mairie',
                        'geometry' => '{"type":"LineString","coordinates":[[2.3477,48.9053],[2.3485,48.9049],[2.3493,48.9046]]}',
                        'direction' => $direction,
                    ],
                ]],
            ]],
        ];
    }

    public function testAddOneWayRegulation(): void
    {
        $client = static::createClient();
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ];

        $client->request('POST', '/api/regulations', [], [], $headers, json_encode($this->oneWayPayload('F2025-sens-unique', 'A_TO_B')));
        $this->assertResponseStatusCodeSame(201);

        $client->request('GET', '/api/regulations/F2025-sens-unique', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $measure = json_decode($client->getResponse()->getContent(), true)['measures'][0];
        $this->assertSame('oneWay', $measure['type']);
        $this->assertSame('A_TO_B', $measure['locations'][0]['rawGeoJSON']['direction']);
    }

    public function testAddOneWayRegulationRefusesBothDirections(): void
    {
        $client = static::createClient();

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($this->oneWayPayload('F2025-sens-unique-double', 'BOTH')),
        );

        $this->assertResponseStatusCodeSame(422);

        $data = json_decode($client->getResponse()->getContent(), true);
        $violations = array_column($data['violations'], 'title', 'propertyPath');
        $this->assertSame(
            ['locations[0].rawGeoJSON.direction' => 'Un sens unique ne s\'applique que dans un sens : choisissez « A vers B » ou « B vers A ».'],
            $violations,
        );
    }

    public function testAddRegulationTimeSlotRoundTripsInClientTimezone(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/timeslot-tz',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Créneau horaire fuseau',
            'measures' => [[
                'type' => 'speedLimitation',
                'maxSpeed' => 30,
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-20T13:01:02.887Z',
                    'endTime' => '2025-10-20T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => false,
                    'timeSlots' => [[
                        // Wall-clock 09:00-17:00, offset is irrelevant on purpose.
                        'startTime' => '2025-10-16T09:00:00+05:00',
                        'endTime' => '2025-10-16T17:00:00+05:00',
                    ]],
                ]],
                'locations' => [[
                    'roadType' => 'lane',
                    'namedStreet' => [
                        'cityCode' => '93070',
                        'cityLabel' => 'saint ouen sur seine',
                        'roadName' => 'rue eugène berthoud',
                        'direction' => 'BOTH',
                    ],
                ]],
            ]],
        ];

        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ];

        $client->request('POST', '/api/regulations', [], [], $headers, json_encode($payload));
        $this->assertResponseStatusCodeSame(201);

        $client->request('GET', '/api/regulations/F2025/timeslot-tz', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);

        $data = json_decode($client->getResponse()->getContent(), true);
        $timeSlot = $data['measures'][0]['periods'][0]['timeSlots'][0];

        // The wall-clock times submitted must be read back identically (client timezone).
        $this->assertSame('09:00:00', (new \DateTimeImmutable($timeSlot['startTime']))->format('H:i:s'));
        $this->assertSame('17:00:00', (new \DateTimeImmutable($timeSlot['endTime']))->format('H:i:s'));
    }

    public function testAddRegulationWithZone(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/zone',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Restriction sur une zone',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                ]],
                'locations' => [[
                    'roadType' => 'zone',
                    'zone' => [
                        'label' => 'Quartier de la Rue Ardoin',
                        'geometry' => '{"type":"Polygon","coordinates":[[[2.325,48.9125],[2.331,48.9125],[2.331,48.9152],[2.325,48.9152],[2.325,48.9125]]]}',
                    ],
                ]],
            ]],
        ];

        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ];

        $client->request('POST', '/api/regulations', [], [], $headers, json_encode($payload));
        $this->assertResponseStatusCodeSame(201);

        $client->request('GET', '/api/regulations/F2025/zone', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);

        $data = json_decode($client->getResponse()->getContent(), true);
        $location = $data['measures'][0]['locations'][0];

        $this->assertSame('zone', $location['roadType']);
        $this->assertSame('Quartier de la Rue Ardoin', $location['zone']['label']);

        // La géométrie de la localisation contient les tronçons de rues couverts par le périmètre dessiné.
        $geometry = json_decode((string) $location['geometry'], true);
        $this->assertIsArray($geometry);
        $this->assertNotEmpty($geometry['geometries'] ?? $geometry['coordinates']);
    }

    public function testAddRegulationZoneWithoutStreets(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/zone-sans-rue',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Zone sans rue',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                ]],
                'locations' => [[
                    'roadType' => 'zone',
                    'zone' => [
                        'label' => 'Zone sans rue',
                        'geometry' => '{"type":"Polygon","coordinates":[[[2.4013,48.943],[2.4027,48.943],[2.4027,48.944],[2.4013,48.944],[2.4013,48.943]]]}',
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(400);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(400, $data['status']);
        $this->assertSame('Aucune rue n\'a été trouvée à l\'intérieur de la zone dessinée. Modifiez le tracé pour qu\'il contienne au moins une rue.', $data['detail']);
    }

    public function testAddRegulationZoneWithoutStreetsWithAcceptWithErrors(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/zone-sans-rue',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Zone sans rue',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                ]],
                'locations' => [[
                    'roadType' => 'zone',
                    'zone' => [
                        'label' => 'Zone sans rue',
                        'geometry' => '{"type":"Polygon","coordinates":[[[2.4013,48.943],[2.4027,48.943],[2.4027,48.944],[2.4013,48.944],[2.4013,48.943]]]}',
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations?acceptWithErrors=true',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        // Seule localisation rejetée : l'arrêté n'est pas enregistré
        $this->assertResponseStatusCodeSame(422);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(422, $data['status']);
        $this->assertCount(1, $data['rejectedLocations']);
        $this->assertSame([[
            'propertyPath' => 'measures[0].locations[0]',
            'title' => 'Aucune rue n\'a été trouvée à l\'intérieur de la zone dessinée. Modifiez le tracé pour qu\'il contienne au moins une rue.',
        ]], $data['rejectedLocations'][0]['errors']);
        $this->assertSame('zone', $data['rejectedLocations'][0]['location']['roadType']);
    }

    public function testAddRegulationWithInvalidCredentials(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'API-INT-0002',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'otherCategoryText' => null,
            'title' => 'Travaux de voirie via API (invalid credentials)',
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'aaa',
                'HTTP_X_CLIENT_SECRET' => 'bbb',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(401);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $response = $client->getResponse();
        $data = json_decode($response->getContent(), true);
        $this->assertSame(['message' => 'Unauthorized'], $data);
    }

    /**
     * @param array<string, mixed> $measure valeurs de la mesure à surcharger
     *
     * @return array<string, mixed>
     */
    private function zfePayload(string $identifier, array $measure = [], ?string $category = null): array
    {
        return [
            'identifier' => $identifier,
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => $category ?? RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ZFE->value,
            'title' => 'Zone à faibles émissions',
            'measures' => [array_merge([
                'type' => 'noEntry',
                'vehicleSet' => [
                    'allVehicles' => false,
                    'restrictedTypes' => ['critair'],
                    'critairTypes' => ['critair4', 'critair5'],
                ],
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-17T13:01:02.887Z',
                    'endTime' => '2025-10-17T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                ]],
                'locations' => [[
                    'roadType' => 'wholeCity',
                    'wholeCity' => ['cityCode' => '93070', 'cityLabel' => 'Saint-Ouen-sur-Seine'],
                ]],
            ], $measure)],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postRegulation(KernelBrowser $client, array $payload): void
    {
        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );
    }

    public function testAddZfeRegulation(): void
    {
        $client = static::createClient();

        $payload = $this->zfePayload('ZFE-2025-001', [
            'vehicleSet' => [
                'allVehicles' => false,
                'restrictedTypes' => ['critair', 'passengerCar', 'lightCommercialVehicle', 'bus', 'motorcycle'],
                'critairTypes' => ['critair4', 'critair5'],
                'exemptedTypes' => ['military', 'emergencyServices', 'lowEmissionPublicTransport', 'disabledWithPermit', 'zfePass', 'other'],
                'otherExemptedTypeText' => 'Véhicules de collection',
            ],
        ]);
        $payload['websiteUrl'] = 'https://www.exemple.fr/zfe';

        $this->postRegulation($client, $payload);
        $this->assertResponseStatusCodeSame(201);

        // Aller-retour : le lien et les catégories de véhicules sont restitués par l'API de lecture
        $client->request('GET', '/api/regulations/ZFE-2025-001', [], [], [
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ]);
        $this->assertResponseStatusCodeSame(200);

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame('zfe', $data['subject']);
        $this->assertSame('https://www.exemple.fr/zfe', $data['websiteUrl']);
        $this->assertSame(
            ['passengerCar', 'lightCommercialVehicle', 'bus', 'motorcycle', 'critair4', 'critair5'],
            array_column($data['measures'][0]['vehicleSet']['restrictedTypes'], 'name'),
        );
        $this->assertSame(
            ['military', 'emergencyServices', 'lowEmissionPublicTransport', 'disabledWithPermit', 'zfePass', 'Véhicules de collection'],
            array_column($data['measures'][0]['vehicleSet']['exemptedTypes'], 'name'),
        );
    }

    public function testAddZfeRegulationRefusesOtherExemptions(): void
    {
        $client = static::createClient();

        $this->postRegulation($client, $this->zfePayload('ZFE-2025-005', [
            'vehicleSet' => [
                'allVehicles' => false,
                'restrictedTypes' => ['critair'],
                'critairTypes' => ['critair5'],
                'exemptedTypes' => ['military', 'taxi', 'bicycle'],
            ],
        ]));
        $this->assertResponseStatusCodeSame(422);

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame(
            ['vehicleSet.exemptedTypes' => 'Un arrêté ZFE n\'admet que les dérogations prévues pour les ZFE. Décrivez les autres dans « Autres ».'],
            array_column($data['violations'], 'title', 'propertyPath'),
        );
    }

    public function testWebsiteUrlIsIgnoredOutsideZfeAndValidated(): void
    {
        $client = static::createClient();

        // Hors ZFE, le lien n'est pas conservé
        $payload = $this->zfePayload('F2025-site-hors-zfe', ['vehicleSet' => ['allVehicles' => true]]);
        $payload['subject'] = RegulationSubjectEnum::EVENT->value;
        $payload['websiteUrl'] = 'https://www.exemple.fr/evenement';
        $this->postRegulation($client, $payload);
        $this->assertResponseStatusCodeSame(201);

        $client->request('GET', '/api/regulations/F2025-site-hors-zfe', [], [], [
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ]);
        $this->assertNull(json_decode($client->getResponse()->getContent(), true)['websiteUrl']);

        // En ZFE, le lien doit être une URL
        $payload = $this->zfePayload('ZFE-2025-site-invalide');
        $payload['websiteUrl'] = 'pas une adresse';
        $this->postRegulation($client, $payload);
        $this->assertResponseStatusCodeSame(422);

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame(
            ['generalInfo.websiteUrl' => 'Cette valeur n\'est pas une URL valide.'],
            array_column($data['violations'], 'title', 'propertyPath'),
        );
    }

    public function testAddZfeRegulationRequiresCritair(): void
    {
        $client = static::createClient();

        $this->postRegulation($client, $this->zfePayload('ZFE-2025-004', [
            'vehicleSet' => [
                'allVehicles' => false,
                'restrictedTypes' => ['passengerCar', 'dimensions'],
                'maxHeight' => 2.5,
            ],
        ]));
        $this->assertResponseStatusCodeSame(422);

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame(
            [
                'Un arrêté ZFE doit préciser les catégories Crit\'Air concernées.',
                'Un arrêté ZFE ne peut viser que des catégories Crit\'Air et des catégories de véhicules.',
            ],
            array_column($data['violations'], 'title'),
        );
        $this->assertSame(
            ['vehicleSet.restrictedTypes', 'vehicleSet.restrictedTypes'],
            array_column($data['violations'], 'propertyPath'),
        );
    }

    public function testAddZfeRegulationMustBeTemporary(): void
    {
        $client = static::createClient();

        $this->postRegulation(
            $client,
            $this->zfePayload('ZFE-2025-002', category: RegulationOrderCategoryEnum::PERMANENT_REGULATION->value),
        );
        $this->assertResponseStatusCodeSame(422);

        $data = json_decode($client->getResponse()->getContent(), true);
        $violations = array_column($data['violations'], 'title', 'propertyPath');
        $this->assertSame(
            ['generalInfo.category' => 'Les arrêtés ZFE sont obligatoirement temporaires.'],
            $violations,
        );
    }

    public function testAddZfeRegulationRefusesOtherTypesAllVehiclesAndRoads(): void
    {
        $client = static::createClient();

        $this->postRegulation($client, $this->zfePayload('ZFE-2025-003', [
            'type' => 'speedLimitation',
            'maxSpeed' => 30,
            'vehicleSet' => ['allVehicles' => true],
            'locations' => [[
                'roadType' => 'lane',
                'namedStreet' => ['cityCode' => '93070', 'cityLabel' => 'Saint-Ouen-sur-Seine', 'roadName' => 'Rue Ardoin'],
            ]],
        ]));
        $this->assertResponseStatusCodeSame(422);

        $data = json_decode($client->getResponse()->getContent(), true);
        $violations = array_column($data['violations'], 'title', 'propertyPath');
        $this->assertSame(
            [
                'type' => 'Un arrêté ZFE ne peut porter que sur une circulation interdite ou un stationnement interdit.',
                'vehicleSet.allVehicles' => 'Un arrêté ZFE doit préciser les véhicules concernés.',
                'locations[0].roadType' => 'Un arrêté ZFE s\'applique à une ville entière ou à une zone.',
            ],
            $violations,
        );
    }

    public function testAddRegulationValidationErrors(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => '',
            'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
            'category' => 'invalidCategory',
            'subject' => RegulationSubjectEnum::OTHER->value,
            'title' => '',
            'measures' => null,
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(422);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(422, $data['status']);
        $this->assertSame('Validation failed', $data['detail']);
        $this->assertIsArray($data['violations']);

        $paths = array_map(static fn (array $v) => $v['propertyPath'], $data['violations']);
        $this->assertContains('generalInfo.category', $paths);
        $this->assertContains('generalInfo.identifier', $paths);
        $this->assertContains('generalInfo.otherCategoryText', $paths);
        $this->assertContains('generalInfo.title', $paths);
        $this->assertContains('measureDtos', $paths);
    }

    public function testAddRegulationLaneGeocodingFailure(): void
    {
        $client = static::createClient();

        $payload = json_encode([
            'identifier' => 'API-INT-0004',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'otherCategoryText' => null,
            'title' => 'Géocodage voie en échec',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                ]],
                'locations' => [[
                    'roadType' => 'lane',
                    'namedStreet' => [
                        'isEntireStreet' => true,
                        'cityCode' => '59368',
                        'cityLabel' => 'La Madeleine (59110)',
                        'roadBanId' => '12345_6789',
                        'roadName' => 'Rue inconnue',
                    ],
                ]],
            ]],
        ]);

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            $payload,
        );

        $this->assertResponseStatusCodeSame(400);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(400, $data['status']);
        $this->assertStringStartsWith('Cette adresse n’est pas reconnue.', (string) $data['detail']);
    }

    public function testAddRegulationLaneOrganizationOutOfPerimeter(): void
    {
        $client = static::createClient();

        $payload = json_encode([
            'identifier' => 'API-INT-0005',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'otherCategoryText' => null,
            'title' => 'Hors périmètre org',
            'measures' => [[
                'type' => 'noEntry',
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                    'isPermanent' => true,
                ]],
                'locations' => [[
                    'roadType' => 'lane',
                    'namedStreet' => [
                        'cityCode' => '44195',
                        'cityLabel' => 'Savenay (44260)',
                        'roadBanId' => '44195_0137',
                        'roadName' => 'Route du Grand Brossais',
                        'fromHouseNumber' => '15',
                        'toHouseNumber' => '37bis',
                        'direction' => 'BOTH',
                    ],
                ]],
            ]],
        ]);

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            $payload,
        );

        $this->assertResponseStatusCodeSame(400);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame(400, $data['status']);
        $this->assertStringStartsWith('L\'organisation "" ne semble pas avoir les compétences pour intervenir sur ce linéaire de route. S\'il s\'agit d\'une erreur, vous pouvez contacter le support DiaLog', (string) $data['detail']);
    }

    public function testNoLocationWithMultipleViolations(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'API-LOC-0001',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Aucune localisation',
            'measures' => [[
                'type' => 'speedLimitation',
                'maxSpeed' => 30,
                'periods' => [['isPermanent' => true]],
                'locations' => [[
                    'roadType' => 'lane',
                    // pas de namedStreet/departmentalRoad/nationalRoad/rawGeoJSON
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(422);
        $data = json_decode($client->getResponse()->getContent(), true);

        $this->assertIsArray($data);
        $this->assertSame(422, $data['status']);
        $this->assertSame('Cette valeur ne doit pas être vide.', $data['violations'][0]['title']);
        $this->assertSame('Cette valeur ne doit pas être vide.', $data['violations'][1]['title']);
        $this->assertSame('Un seul type de localisation doit être renseigné (voie nommée, route départementale, route nationale, GeoJSON brut, ville entière ou tracé de zone).', $data['violations'][2]['title']);
        $this->assertSame('La section de localisation doit correspondre à la valeur de type de voie (roadType).', $data['violations'][3]['title']);
    }

    public function testAddRegulationWithoutPeriods(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'API-PERIOD-0001',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Aucune période',
            'measures' => [[
                'type' => 'speedLimitation',
                'maxSpeed' => 30,
                'periods' => [],
                'locations' => [[
                    'roadType' => 'lane',
                    'namedStreet' => [
                        'cityCode' => '93070',
                        'cityLabel' => 'saint ouen sur seine',
                        'roadName' => 'rue eugène berthoud',
                        'direction' => 'BOTH',
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(422);
        $data = json_decode($client->getResponse()->getContent(), true);

        $this->assertIsArray($data);
        $this->assertSame(422, $data['status']);
        $paths = array_map(static fn (array $v) => $v['propertyPath'], $data['violations']);
        $this->assertContains('periods', $paths);
    }

    public function testAddRegulationWithWholeCityAndExceptions(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/VILLE-001',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Circulation interdite dans toute la commune',
            'measures' => [[
                'type' => 'noEntry',
                'vehicleSet' => ['allVehicles' => true],
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-17T13:01:02.887Z',
                    'endTime' => '2025-10-17T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                ]],
                'locations' => [[
                    'roadType' => 'wholeCity',
                    'wholeCity' => [
                        'cityCode' => '93070',
                        'cityLabel' => 'Saint-Ouen-sur-Seine',
                        'exceptions' => [
                            [
                                // Voie entière : la ville est héritée de la localisation parente
                                'roadType' => 'lane',
                                'namedStreet' => ['roadName' => 'Rue Ardoin'],
                            ],
                            [
                                'roadType' => 'departmentalRoad',
                                'departmentalRoad' => [
                                    'administrator' => 'Ardèche',
                                    'roadNumber' => 'D906',
                                    'fromPointNumber' => '34',
                                    'fromSide' => 'U',
                                    'toPointNumber' => '35',
                                    'toSide' => 'U',
                                ],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(201);

        // Aller-retour : les exceptions sont restituées par l'API de lecture.
        $client->request(
            'GET',
            '/api/regulations/F2025/VILLE-001',
            [],
            [],
            [
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
        );

        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($client->getResponse()->getContent(), true);

        $location = $data['measures'][0]['locations'][0];
        $this->assertSame('wholeCity', $location['roadType']);
        $this->assertSame('93070', $location['wholeCity']['cityCode']);

        $exceptions = $location['wholeCity']['exceptions'];
        $this->assertCount(2, $exceptions);
        $this->assertSame('lane', $exceptions[0]['roadType']);
        $this->assertSame('Rue Ardoin', $exceptions[0]['label']);
        $this->assertSame('departmentalRoad', $exceptions[1]['roadType']);
        $this->assertSame('D906', $exceptions[1]['label']);
        $this->assertSame('Ardèche', $exceptions[1]['numberedRoad']['administrator']);
        $this->assertSame('34', $exceptions[1]['numberedRoad']['fromPointNumber']);
    }

    public function testAddRegulationWithEntireNumberedRoads(): void
    {
        $client = static::createClient();
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CLIENT_ID' => 'clientId',
            'HTTP_X_CLIENT_SECRET' => 'clientSecret',
        ];

        // Sans PR de début ni de fin, une route numérotée est prise en entier (#2237),
        // en localisation comme en exception.
        $payload = [
            'identifier' => 'F2025/ROUTE-ENTIERE',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Circulation interdite sur toute la D14',
            'measures' => [[
                'type' => 'noEntry',
                'vehicleSet' => ['allVehicles' => true],
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-17T13:01:02.887Z',
                    'endTime' => '2025-10-17T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                ]],
                'locations' => [
                    [
                        'roadType' => 'departmentalRoad',
                        'departmentalRoad' => [
                            'administrator' => 'Seine-Saint-Denis',
                            'roadNumber' => 'D14',
                        ],
                    ],
                    [
                        'roadType' => 'wholeCity',
                        'wholeCity' => [
                            'cityCode' => '93070',
                            'cityLabel' => 'Saint-Ouen-sur-Seine',
                            'exceptions' => [[
                                'roadType' => 'departmentalRoad',
                                'departmentalRoad' => [
                                    'administrator' => 'Ardèche',
                                    'roadNumber' => 'D906',
                                ],
                            ]],
                        ],
                    ],
                ],
            ]],
        ];

        $client->request('POST', '/api/regulations', [], [], $headers, json_encode($payload));
        $this->assertResponseStatusCodeSame(201);

        $client->request('GET', '/api/regulations/F2025/ROUTE-ENTIERE', [], [], $headers);
        $this->assertResponseStatusCodeSame(200);
        $locations = json_decode($client->getResponse()->getContent(), true)['measures'][0]['locations'];

        $this->assertSame('departmentalRoad', $locations[0]['roadType']);
        $this->assertSame('D14', $locations[0]['numberedRoad']['roadNumber']);
        $this->assertNull($locations[0]['numberedRoad']['fromPointNumber']);
        $this->assertNull($locations[0]['numberedRoad']['fromSide']);
        $this->assertNull($locations[0]['numberedRoad']['toPointNumber']);
        $this->assertNull($locations[0]['numberedRoad']['toSide']);
        $this->assertSame('BOTH', $locations[0]['numberedRoad']['direction']);

        $exception = $locations[1]['wholeCity']['exceptions'][0];
        $this->assertSame('departmentalRoad', $exception['roadType']);
        $this->assertSame('D906', $exception['label']);
        $this->assertNull($exception['numberedRoad']['fromPointNumber']);
    }

    public function testAddRegulationWithIncompleteNumberedRoadSection(): void
    {
        $client = static::createClient();

        // Un seul PR fourni : section incomplète, la route n'est pas prise en entier
        $payload = [
            'identifier' => 'F2025/SECTION-INCOMPLETE',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Section incomplète',
            'measures' => [[
                'type' => 'noEntry',
                'vehicleSet' => ['allVehicles' => true],
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-17T13:01:02.887Z',
                    'endTime' => '2025-10-17T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                ]],
                'locations' => [[
                    'roadType' => 'departmentalRoad',
                    'departmentalRoad' => [
                        'administrator' => 'Seine-Saint-Denis',
                        'roadNumber' => 'D14',
                        'fromPointNumber' => '1',
                        'fromSide' => 'U',
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(422);
        $violations = array_column(json_decode($client->getResponse()->getContent(), true)['violations'], 'title', 'propertyPath');
        $this->assertArrayHasKey('locations[0].departmentalRoad.toPointNumber', $violations);
        $this->assertArrayHasKey('locations[0].departmentalRoad.toSide', $violations);
        $this->assertArrayNotHasKey('locations[0].departmentalRoad.fromPointNumber', $violations);
    }

    public function testAddRegulationWithZoneExceptions(): void
    {
        $client = static::createClient();

        $payload = [
            'identifier' => 'F2025/ZONE-001',
            'status' => RegulationOrderRecordStatusEnum::DRAFT->value,
            'category' => RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value,
            'subject' => RegulationSubjectEnum::ROAD_MAINTENANCE->value,
            'title' => 'Restriction de zone avec exception',
            'measures' => [[
                'type' => 'noEntry',
                'vehicleSet' => ['allVehicles' => true],
                'periods' => [[
                    'startDate' => '2025-10-16T13:01:02.887Z',
                    'startTime' => '2025-10-16T13:01:02.887Z',
                    'endDate' => '2025-10-17T13:01:02.887Z',
                    'endTime' => '2025-10-17T13:01:02.887Z',
                    'recurrenceType' => 'everyDay',
                ]],
                'locations' => [[
                    'roadType' => 'zone',
                    'zone' => [
                        'label' => 'Quartier de la Rue Ardoin',
                        // Périmètre englobant la Rue Ardoin à Saint-Ouen-sur-Seine (93070)
                        'geometry' => '{"type":"Polygon","coordinates":[[[2.3215,48.9075],[2.331,48.9075],[2.331,48.916],[2.3215,48.916],[2.3215,48.9075]]]}',
                        'exceptions' => [[
                            // Pour une zone, la ville de l'exception doit être renseignée
                            'roadType' => 'lane',
                            'namedStreet' => [
                                'cityCode' => '93070',
                                'cityLabel' => 'Saint-Ouen-sur-Seine',
                                'roadName' => 'Rue Ardoin',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $client->request(
            'POST',
            '/api/regulations',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
            json_encode($payload),
        );

        $this->assertResponseStatusCodeSame(201);

        $client->request(
            'GET',
            '/api/regulations/F2025/ZONE-001',
            [],
            [],
            [
                'HTTP_X_CLIENT_ID' => 'clientId',
                'HTTP_X_CLIENT_SECRET' => 'clientSecret',
            ],
        );

        $this->assertResponseStatusCodeSame(200);
        $data = json_decode($client->getResponse()->getContent(), true);

        $location = $data['measures'][0]['locations'][0];
        $this->assertSame('zone', $location['roadType']);

        $exceptions = $location['zone']['exceptions'];
        $this->assertCount(1, $exceptions);
        $this->assertSame('lane', $exceptions[0]['roadType']);
        $this->assertSame('Rue Ardoin', $exceptions[0]['label']);
    }
}
