<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter;

use App\Application\Exception\GeocodingAddressNotFoundException;
use App\Application\Exception\GeocodingFailureException;
use App\Application\Exception\GeocodingUnavailableException;
use App\Application\GeocoderInterface;
use App\Domain\Geography\Coordinates;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class APIAdresseGeocoder implements GeocoderInterface
{
    // Prevent user from trying to search for roads using these city codes.
    // For example, BDTOPO only knows about the Paris arrondissements (75101, 75102...), not about the city of Paris (75056).
    private const IGNORE_CITY_CODES = [
        '75056', // Paris
        '13055', // Marseille
        '69123', // Lyon
    ];

    public function __construct(
        private HttpClientInterface $apiAdresseClient,
    ) {
    }

    public function computeCoordinates(string $address, string $cityCode, string $type = 'housenumber'): Coordinates
    {
        // See: https://geoservices.ign.fr/documentation/services/services-geoplateforme/geocodage

        $query = [
            'q' => $address,
            'limit' => 1,
            'type' => $type,
            'citycode' => $cityCode,
        ];

        $response = $this->apiAdresseClient->request('GET', '/geocodage/search', [
            'headers' => [
                'Accept' => 'application/json',
            ],
            'query' => $query,
        ]);

        $requestUrl = $response->getInfo()['url'];
        $errorMsgPrefix = \sprintf('requesting %s', $requestUrl);

        try {
            $statusCode = $response->getStatusCode();

            // Check the response status...

            if ($statusCode >= 500 || $statusCode === 429) {
                $message = \sprintf('%s: server error: HTTP %d', $errorMsgPrefix, $statusCode);
                throw new GeocodingUnavailableException($message);
            }

            if ($statusCode >= 400) {
                $message = \sprintf('%s: client error: HTTP %d', $errorMsgPrefix, $statusCode);
                throw new GeocodingFailureException($message);
            }

            if ($statusCode >= 300) {
                $message = \sprintf('%s: too many redirects: HTTP %d', $errorMsgPrefix, $statusCode);
                throw new GeocodingUnavailableException($message);
            }

            // API Adresse returns a GeoJSON `FeatureCollection` object.
            // Decode it carefully according to the spec.
            // See: https://www.rfc-editor.org/rfc/rfc7946#section-3.3

            $data = $response->toArray(false);
        } catch (TransportExceptionInterface $exc) {
            $message = \sprintf('%s: transport error: %s', $errorMsgPrefix, $exc->getMessage());
            throw new GeocodingUnavailableException($message, previous: $exc);
        } catch (DecodingExceptionInterface $exc) {
            $message = \sprintf('%s: invalid json: %s', $errorMsgPrefix, $exc->getMessage());
            throw new GeocodingUnavailableException($message, previous: $exc);
        }

        // We want $data['features'][0]['geometry']['coordinates'].

        if (!\array_key_exists('features', $data)) {
            $message = \sprintf('%s: key error: features', $errorMsgPrefix);
            throw new GeocodingUnavailableException($message);
        }

        if (\count($data['features']) === 0) {
            $message = \sprintf('%s: address not found', $errorMsgPrefix);
            throw new GeocodingAddressNotFoundException($message);
        }

        $point = $data['features'][0];

        if (!\array_key_exists('geometry', $point)) {
            $message = \sprintf('%s: key error: geometry', $errorMsgPrefix);
            throw new GeocodingUnavailableException($message);
        }

        if (!\array_key_exists('coordinates', $point['geometry'])) {
            $message = \sprintf('%s: key error: coordinates', $errorMsgPrefix);
            throw new GeocodingUnavailableException($message);
        }

        // GeoJSON uses (longitude, latitude).
        // See: https://www.rfc-editor.org/rfc/rfc7946#section-3.1.1
        $lonLat = $point['geometry']['coordinates'];

        if (\count($lonLat) !== 2) {
            $message = \sprintf('%s: expected 2 coordinates, got %d', $errorMsgPrefix, \count($lonLat));
            throw new GeocodingUnavailableException($message);
        }

        return Coordinates::fromLonLat($lonLat[0], $lonLat[1]);
    }

    public function findCities(string $search): array
    {
        if (\strlen($search) < 3) {
            // APIAdresse returns error if search string has length strictly less than 3.
            return [];
        }

        $response = $this->apiAdresseClient->request('GET', '/geocodage/search', [
            'headers' => [
                'Accept' => 'application/json',
            ],
            'query' => [
                'q' => $search,
                'autocomplete' => '1',
                'limit' => 7,
                'type' => 'municipality',
            ],
        ]);

        try {
            $data = $response->toArray(throw: true);
            $cities = [];

            foreach ($data['features'] as $feature) {
                if (!isset($feature['properties']['citycode'], $feature['properties']['city'], $feature['properties']['postcode'])) {
                    continue;
                }

                if (\in_array($feature['properties']['citycode'], self::IGNORE_CITY_CODES)) {
                    continue;
                }

                $label = \sprintf('%s (%s)', $feature['properties']['city'], $feature['properties']['postcode']);

                $cities[] = [
                    'label' => $label,
                    'code' => $feature['properties']['citycode'],
                ];
            }

            return $cities;
        } catch (\Exception $exc) {
            \Sentry\captureException($exc);

            return [];
        }
    }

    public function findNamedStreets(string $search, string $cityCode): array
    {
        if (\strlen($search) < 3) {
            // APIAdresse returns error if search string has length strictly less than 3.
            return [];
        }

        $response = $this->apiAdresseClient->request('GET', '/geocodage/search', [
            'headers' => [
                'Accept' => 'application/json',
            ],
            'query' => [
                'q' => $search,
                'autocomplete' => '1',
                'limit' => 7,
                'citycode' => $cityCode,
            ],
        ]);

        try {
            $data = $response->toArray(throw: true);
            $namedStreets = [];

            foreach ($data['features'] as $feature) {
                $namedStreets[] = [
                    'roadBanId' => $feature['properties']['id'],
                    'roadName' => isset($feature['properties']['street']) ? $feature['properties']['street'] : $feature['properties']['name'],
                ];
            }

            return $namedStreets;
        } catch (\Exception $exc) {
            \Sentry\captureException($exc);

            return [];
        }
    }

    public function getRoadBanId(string $search, string $cityCode): string
    {
        $namedStreets = $this->findNamedStreets($search, $cityCode);

        if (empty($namedStreets)) {
            throw new GeocodingFailureException(\sprintf("no named street found for search='%s' and cityCode='%s'", $search, $cityCode));
        }

        return $namedStreets[0]['roadBanId'];
    }
}
