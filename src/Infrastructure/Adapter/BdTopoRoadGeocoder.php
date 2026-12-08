<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter;

use App\Application\Exception\AbscissaOutOfRangeException;
use App\Application\Exception\GeocodingAddressNotFoundException;
use App\Application\Exception\GeocodingFailureException;
use App\Application\Exception\GeocodingUnavailableException;
use App\Application\Exception\IntersectionGeocodingFailureException;
use App\Application\Exception\RoadGeocodingFailureException;
use App\Application\IntersectionGeocoderInterface;
use App\Application\Organization\View\MapBboxView;
use App\Application\RoadGeocoderInterface;
use App\Domain\Geography\Coordinates;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;

final class BdTopoRoadGeocoder implements RoadGeocoderInterface, IntersectionGeocoderInterface
{
    public function __construct(
        private Connection $bdtopo2025Connection,
    ) {
    }

    public function computeRoadLine(string $roadBanId): string
    {
        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                '
                    SELECT ST_AsGeoJSON(ST_Force2D(f_ST_NormalizeGeometryCollection(ST_Collect(geometrie)))) AS geometry
                    FROM troncon_de_route
                    WHERE identifiant_voie_ban_gauche IN (:road_ban_id_lower, :road_ban_id_upper)
                ',
                [
                    'road_ban_id_lower' => strtolower($roadBanId),
                    'road_ban_id_upper' => strtoupper($roadBanId),
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Road line query has failed', $exc);
        }

        if ($rows && $rows[0]['geometry']) {
            return $rows[0]['geometry'];
        }

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                '
                    SELECT ST_AsGeoJSON(ST_Force2D(f_ST_NormalizeGeometryCollection(ST_Collect(vn.geometrie)))) AS geometry
                    FROM voie_nommee vn
                    WHERE vn.identifiant_voie_ban IN (:road_ban_id_lower, :road_ban_id_upper)
                ',
                [
                    'road_ban_id_lower' => strtolower($roadBanId),
                    'road_ban_id_upper' => strtoupper($roadBanId),
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Road line query has failed', $exc);
        }

        if ($rows && $rows[0]['geometry']) {
            return $rows[0]['geometry'];
        }

        $message = \sprintf("no result found for roadBanId='%s'", $roadBanId);
        throw new GeocodingAddressNotFoundException($message);
    }

    // ~3 mètres en degrés (SRID 4326) : tolérance pour soustraire les géométries d'exception,
    // qui peuvent provenir d'une source différente (troncon_de_route) de la géométrie de base
    // (voie_nommee pour une ville, tracé dessiné pour une zone ou un tracé libre).
    private const SUBTRACT_BUFFER_DEG = 0.00003;

    public function computeCityGeometry(string $cityCode, array $excludedRoadBanIds = [], array $subtractGeometries = []): string
    {
        $params = ['city_code' => $cityCode];
        $types = [];

        // /!\ Le "IS NULL OR" est requis : certains tronçons n'ont pas d'identifiant_voie_ban,
        // et un "NOT IN" seul les exclurait silencieusement (logique SQL tri-valuée avec NULL).
        $excludeClause = '';
        if (\count($excludedRoadBanIds) > 0) {
            $excludeClause = 'AND (identifiant_voie_ban IS NULL OR identifiant_voie_ban NOT IN (:excluded_road_ban_ids))';
            $params['excluded_road_ban_ids'] = $excludedRoadBanIds;
            $types['excluded_road_ban_ids'] = ArrayParameterType::STRING;
        }

        $hasSubtract = \count($subtractGeometries) > 0;

        if (!$hasSubtract) {
            // Chemin rapide : ST_Collect regroupe les lignes sans les fusionner (pas de soustraction géométrique).
            $cityExpr = 'ST_Collect(geometrie)';
        } else {
            // ST_Union fusionne les lignes dupliquées/superposées pour que ST_Difference se comporte correctement.
            $subtractExprs = [];
            foreach ($subtractGeometries as $i => $geometry) {
                $key = 'subtract_' . $i;
                $subtractExprs[] = \sprintf('ST_GeomFromGeoJSON(:%s)', $key);
                $params[$key] = $geometry;
            }
            $params['buffer'] = self::SUBTRACT_BUFFER_DEG;
            $cityExpr = \sprintf(
                'ST_Difference(ST_Union(geometrie), ST_Buffer(ST_Union(ARRAY[%s]), :buffer))',
                implode(', ', $subtractExprs),
            );
        }

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                \sprintf(
                    'SELECT ST_AsGeoJSON(ST_Force2D(f_ST_NormalizeGeometryCollection(%s))) AS geometry
                    FROM voie_nommee
                    WHERE insee_commune = :city_code
                    %s',
                    $cityExpr,
                    $excludeClause,
                ),
                $params,
                $types,
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('City geometry query has failed', $exc);
        }

        if ($rows && $rows[0]['geometry']) {
            return $rows[0]['geometry'];
        }

        $message = \sprintf("no result found for cityCode='%s'", $cityCode);
        throw new GeocodingAddressNotFoundException($message);
    }

    public function findCityBbox(string $cityCode): ?MapBboxView
    {
        try {
            $row = $this->bdtopo2025Connection->fetchAssociative(
                'SELECT
                    ST_XMin(env) AS min_lon,
                    ST_YMin(env) AS min_lat,
                    ST_XMax(env) AS max_lon,
                    ST_YMax(env) AS max_lat
                FROM (
                    SELECT ST_Extent(geometrie) AS env
                    FROM voie_nommee
                    WHERE insee_commune IN (:city_codes)
                ) AS t',
                ['city_codes' => self::expandCityCode($cityCode)],
                ['city_codes' => ArrayParameterType::STRING],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('City bbox query has failed', $exc);
        }

        // ST_Extent vaut NULL quand aucune voie ne correspond : la commune est inconnue de BD TOPO.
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

    /**
     * BD TOPO ne connaît pas Paris, Lyon et Marseille en tant que communes, seulement leurs
     * arrondissements (75101…75120, 69381…69389, 13201…13216) : le code INSEE de la commune
     * est remplacé par ceux de ses arrondissements.
     *
     * @return string[]
     */
    private static function expandCityCode(string $cityCode): array
    {
        return match ($cityCode) {
            '75056' => array_map(static fn (int $i) => \sprintf('751%02d', $i), range(1, 20)), // Paris
            '69123' => array_map(static fn (int $i) => \sprintf('6938%d', $i), range(1, 9)), // Lyon
            '13055' => array_map(static fn (int $i) => \sprintf('132%02d', $i), range(1, 16)), // Marseille
            default => [$cityCode],
        };
    }

    public function subtractGeometries(string $geometry, array $subtractGeometries): string
    {
        if (\count($subtractGeometries) === 0) {
            return $geometry;
        }

        $params = [
            'base' => $geometry,
            'buffer' => self::SUBTRACT_BUFFER_DEG,
        ];

        $subtractExprs = [];
        foreach ($subtractGeometries as $i => $subtractGeometry) {
            $key = 'subtract_' . $i;
            $subtractExprs[] = \sprintf('ST_GeomFromGeoJSON(:%s)', $key);
            $params[$key] = $subtractGeometry;
        }

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                \sprintf(
                    // ST_UnaryUnion fusionne les lignes dupliquées/superposées de la géométrie
                    // de base pour que ST_Difference se comporte correctement.
                    'SELECT ST_AsGeoJSON(ST_Force2D(f_ST_NormalizeGeometryCollection(
                        ST_Difference(
                            ST_UnaryUnion(ST_GeomFromGeoJSON(:base)),
                            ST_Buffer(ST_Union(ARRAY[%s]), :buffer)
                        )
                    ))) AS geometry',
                    implode(', ', $subtractExprs),
                ),
                $params,
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Geometry subtraction query has failed', $exc);
        }

        if ($rows && $rows[0]['geometry']) {
            return $rows[0]['geometry'];
        }

        throw new GeocodingFailureException('Geometry subtraction returned no result');
    }

    public function getRoadBanIdFromName(string $roadName, string $inseeCode): string
    {
        $roadBanId = $this->bdtopo2025Connection->fetchOne(
            <<<'SQL'
                SELECT v.identifiant_voie_ban
                FROM voie_nommee AS v
                WHERE f_normalize_accents(v.nom_voie_ban) = f_normalize_accents(:road_name)
                AND v.insee_commune = :insee_code
                LIMIT 1
            SQL,
            [
                'road_name' => $roadName,
                'insee_code' => $inseeCode,
            ],
        );

        if (!empty($roadBanId)) {
            return $roadBanId;
        }

        $message = \sprintf("no result found for roadName='%s' and inseeCode='%s'", $roadName, $inseeCode);
        throw new GeocodingAddressNotFoundException($message);
    }

    public function findNamedStreets(string $search, string $cityCode): array
    {
        if (\strlen($search) < 2) {
            return [];
        }

        $searchEscaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT DISTINCT ON (identifiant_voie_ban) identifiant_voie_ban, nom_voie_ban
                    FROM voie_nommee
                    WHERE insee_commune = :city_code
                    AND f_normalize_accents(nom_voie_ban) LIKE '%' || f_normalize_accents(:search) || '%'
                    ORDER BY identifiant_voie_ban, nom_voie_ban
                    LIMIT 7
                SQL,
                [
                    'city_code' => $cityCode,
                    'search' => $searchEscaped,
                ],
            );
        } catch (\Exception $exc) {
            \Sentry\captureException($exc);

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'roadBanId' => $row['identifiant_voie_ban'],
                'roadName' => $row['nom_voie_ban'],
            ];
        }

        return $result;
    }

    public function findRoads(string $search, string $roadType, string $administrator): array
    {
        $administrator = ucfirst($administrator);

        // Can search for a departmental road with the prefix "RD"
        if (str_starts_with(strtoupper($search), 'RD')) {
            $search = substr($search, 1);
        }

        // Can search for a national road with the prefix "RN"
        if (str_starts_with(strtoupper($search), 'RN')) {
            $search = substr($search, 1);
        }

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                '
                    SELECT DISTINCT numero
                    FROM route_numerotee_ou_nommee
                    WHERE numero LIKE :numero_pattern
                    AND gestionnaire = :gestionnaire
                    AND type_de_route = :type_de_route
                    ORDER BY numero
                    LIMIT 10
                ',
                [
                    'numero_pattern' => \sprintf('%s%%', strtoupper($search)),
                    'gestionnaire' => $administrator,
                    'type_de_route' => $roadType === RoadTypeEnum::DEPARTMENTAL_ROAD->value ? 'Départementale' : 'Nationale',
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Numbered road query has failed', $exc);
        }

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'roadNumber' => $row['numero'],
            ];
        }

        return $results;
    }

    public function computeRoad(string $roadType, string $administrator, string $roadNumber): string
    {
        $numero = strtoupper($roadNumber);
        $administrator = ucfirst($administrator);
        $typeDeRoute = $roadType === RoadTypeEnum::DEPARTMENTAL_ROAD->value ? 'Départementale' : 'Nationale';

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                '
                    SELECT ST_AsGeoJSON(ST_LineMerge(geometrie)) AS geometry
                    FROM route_numerotee_ou_nommee
                    WHERE numero = :numero
                    AND gestionnaire = :gestionnaire
                    AND type_de_route = :type_de_route
                    LIMIT 1
                ',
                [
                    'numero' => $numero,
                    'gestionnaire' => $administrator,
                    'type_de_route' => $typeDeRoute,
                ],
            );
        } catch (\Exception $exc) {
            if (self::isUnavailable($exc)) {
                throw self::queryFailure('Numbered road query has failed', $exc);
            }

            throw new RoadGeocodingFailureException($roadType, \sprintf('Numbered road query has failed: %s', $exc->getMessage()), previous: $exc);
        }

        if ($rows) {
            return $rows[0]['geometry'];
        }

        $message = \sprintf(
            'no result found in route_numerotee_ou_nommee for numero="%s", gestionnaire="%s", type_de_route="%s"',
            $numero,
            $administrator,
            $typeDeRoute,
        );
        throw new RoadGeocodingFailureException($roadType, $message);
    }

    public function findReferencePoints(string $search, string $administrator, string $roadNumber): array
    {
        $administrator = ucfirst($administrator);

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                'SELECT
                    DISTINCT p.numero AS point_number,
                    p.numero::integer AS _point_number_int, -- Must be selected because appears in ORDER BY
                    p.code_insee_du_departement as department_code,
                    (
                        SELECT COUNT(DISTINCT(pp.code_insee_du_departement))
                        FROM point_de_repere AS pp
                        WHERE pp.numero = p.numero
                        AND pp.gestionnaire = p.gestionnaire
                        AND pp.route = p.route
                        AND pp.type_de_pr LIKE \'PR%\'
                    ) AS num_departments
                FROM point_de_repere AS p
                WHERE p.numero LIKE :numero_pattern
                AND p.gestionnaire = :gestionnaire
                AND p.route = :route
                AND p.type_de_pr LIKE \'PR%\'
                ORDER BY p.numero::integer, p.code_insee_du_departement
                ',
                [
                    'numero_pattern' => \sprintf('%s%%', $search),
                    'gestionnaire' => $administrator,
                    'route' => $roadNumber,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Reference points query has failed', $exc);
        }

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'pointNumber' => $row['point_number'],
                'departmentCode' => $row['department_code'],
                'numDepartments' => $row['num_departments'],
            ];
        }

        return $results;
    }

    public function computeReferencePoints(string $administrator, string $roadNumber): string
    {
        $administrator = ucfirst($administrator);

        try {
            // On récupère un marqueur par (département, numéro de PR). Une même route peut
            // traverser plusieurs départements dans lesquels la numérotation des PR redémarre,
            // d'où la clé (département, numéro). On garde un seul côté (DISTINCT ON) car
            // l'affichage est purement informatif.
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                'SELECT DISTINCT ON (p.code_insee_du_departement, p.numero::integer)
                    p.numero AS point_number,
                    p.code_insee_du_departement AS department_code,
                    ST_AsGeoJSON(p.geometrie) AS geometry,
                    (
                        SELECT COUNT(DISTINCT pp.code_insee_du_departement)
                        FROM point_de_repere AS pp
                        WHERE pp.gestionnaire = p.gestionnaire
                        AND pp.route = p.route
                        AND pp.type_de_pr LIKE \'PR%\'
                    ) AS num_departments
                FROM point_de_repere AS p
                WHERE p.gestionnaire = :gestionnaire
                AND p.route = :route
                AND p.type_de_pr LIKE \'PR%\'
                ORDER BY p.code_insee_du_departement, p.numero::integer, p.cote
                ',
                [
                    'gestionnaire' => $administrator,
                    'route' => $roadNumber,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Reference points geometry query has failed', $exc);
        }

        $features = [];

        foreach ($rows as $row) {
            $geometry = json_decode($row['geometry'], associative: true);

            if (!$geometry) {
                continue;
            }

            $departmentCode = $row['department_code'];
            $pointNumber = $row['point_number'];
            $label = $row['num_departments'] > 1 && $departmentCode
                ? \sprintf('%s (dép %s)', $pointNumber, $departmentCode)
                : $pointNumber;

            $features[] = [
                'type' => 'Feature',
                'geometry' => $geometry,
                'properties' => [
                    'pointNumber' => $pointNumber,
                    'departmentCode' => $departmentCode,
                    'label' => $label,
                ],
            ];
        }

        return json_encode([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    public function computeReferencePoint(
        string $roadType,
        string $administrator,
        string $roadNumber,
        ?string $departmentCode,
        string $pointNumber,
        string $side,
        int $abscissa,
    ): Coordinates {
        $administrator = ucfirst($administrator);

        try {
            // Pour trouver un PR+abs, on trouve le PR, puis on remonte sa section de point de repère d'une distance indiquée par :abscissa.
            $row = $this->bdtopo2025Connection->fetchAssociative(
                \sprintf(
                    'WITH pr_section AS (
                        -- Trouver la section qui contient le PR de référence
                        -- On projette en Lambert-93 (EPSG:2154) pour que la fraction (pr_position) soit cohérente avec section_length (mètres)
                        SELECT
                            s.identifiant_de_section,
                            s.geometrie,
                            ST_Length(s.geometrie::geography) AS section_length,
                            ST_LineLocatePoint(ST_Transform(s.geometrie, 2154), ST_Transform(p.geometrie, 2154)) AS pr_position,
                            CASE
                                WHEN (
                                    SELECT ST_LineLocatePoint(ST_Transform(s.geometrie, 2154), ST_Transform(pp_first.geometrie, 2154))
                                    FROM point_de_repere AS pp_first
                                    WHERE pp_first.identifiant_de_section = s.identifiant_de_section
                                    AND pp_first.ordre >= 0
                                    ORDER BY pp_first.ordre ASC
                                    LIMIT 1
                                ) < (
                                    SELECT ST_LineLocatePoint(ST_Transform(s.geometrie, 2154), ST_Transform(pp_last.geometrie, 2154))
                                    FROM point_de_repere AS pp_last
                                    WHERE pp_last.identifiant_de_section = s.identifiant_de_section
                                    AND pp_last.ordre >= 0
                                    ORDER BY pp_last.ordre DESC
                                    LIMIT 1
                                )
                                THEN 1
                                WHEN (
                                    SELECT ST_LineLocatePoint(ST_Transform(s.geometrie, 2154), ST_Transform(pp_first.geometrie, 2154))
                                    FROM point_de_repere AS pp_first
                                    WHERE pp_first.identifiant_de_section = s.identifiant_de_section
                                    AND pp_first.ordre >= 0
                                    ORDER BY pp_first.ordre ASC
                                    LIMIT 1
                                ) > (
                                    SELECT ST_LineLocatePoint(ST_Transform(s.geometrie, 2154), ST_Transform(pp_last.geometrie, 2154))
                                    FROM point_de_repere AS pp_last
                                    WHERE pp_last.identifiant_de_section = s.identifiant_de_section
                                    AND pp_last.ordre >= 0
                                    ORDER BY pp_last.ordre DESC
                                    LIMIT 1
                                )
                                THEN -1
                                -- Fallback : un seul PR sur la section, on compare sa proximité au début de la ligne
                                WHEN ST_Distance(
                                    ST_StartPoint(s.geometrie),
                                    (
                                        SELECT pp.geometrie
                                        FROM point_de_repere AS pp
                                        WHERE pp.identifiant_de_section = s.identifiant_de_section
                                        AND pp.ordre >= 0
                                        ORDER BY pp.ordre ASC
                                        LIMIT 1
                                    )
                                ) < ST_Length(s.geometrie) / 4
                                THEN 1
                                ELSE -1
                            END AS direction
                        FROM point_de_repere AS p
                        LEFT JOIN section_de_points_de_repere AS s
                            ON p.identifiant_de_section = s.identifiant_de_section
                        WHERE p.gestionnaire = :administrator
                        AND p.route = :roadNumber
                        AND p.numero = :pointNumber
                        AND p.cote = :side
                        AND p.type_de_pr LIKE \'PR%%\'
                        %s
                        ORDER BY s.identifiant_de_section
                        LIMIT 1
                    ),
                    next_pr AS (
                        -- Trouver le PR suivant sur la même route
                        SELECT
                            p2.numero,
                            p2.geometrie,
                            s2.identifiant_de_section,
                            s2.geometrie AS section_geometrie,
                            ST_Length(s2.geometrie::geography) AS section_length,
                            ST_LineLocatePoint(ST_Transform(s2.geometrie, 2154), ST_Transform(p2.geometrie, 2154)) AS pr_position
                        FROM pr_section AS ps
                        LEFT JOIN point_de_repere AS p2 ON p2.gestionnaire = :administrator
                            AND p2.route = :roadNumber
                            AND p2.cote = :side
                            AND p2.numero = CAST(:pointNumber + 1 AS VARCHAR)
                            AND p2.type_de_pr LIKE \'PR%%\'
                        LEFT JOIN section_de_points_de_repere AS s2
                            ON p2.identifiant_de_section = s2.identifiant_de_section
                        ORDER BY s2.identifiant_de_section
                        LIMIT 1
                    ),
                    position_calculation AS (
                        -- Calculer la position cible
                        SELECT
                            ps.identifiant_de_section,
                            ps.geometrie,
                            ps.section_length,
                            ps.pr_position,
                            ps.direction,
                            (:abscissa * ps.direction / ps.section_length) AS abscissa_offset,
                            ps.pr_position + (:abscissa * ps.direction / ps.section_length) AS raw_position,
                            CASE
                                WHEN ps.pr_position + (:abscissa * ps.direction / ps.section_length) <= 1.0
                                     AND ps.pr_position + (:abscissa * ps.direction / ps.section_length) >= 0.0 THEN
                                    -- Position dans la section courante
                                    ps.pr_position + (:abscissa * ps.direction / ps.section_length)
                                WHEN ps.pr_position + (:abscissa * ps.direction / ps.section_length) > 1.0
                                     AND np.identifiant_de_section IS NOT NULL THEN
                                    -- Débordement vers la section suivante : calculer la position dans la section du PR suivant
                                    LEAST(
                                        np.pr_position + ((:abscissa * ps.direction - (1.0 - ps.pr_position) * ps.section_length) / np.section_length),
                                        1.0
                                    )
                                WHEN ps.pr_position + (:abscissa * ps.direction / ps.section_length) > 1.0 THEN
                                    -- Pas de section suivante : s\'arrêter à la fin de la section courante
                                    1.0
                                ELSE
                                    -- Position négative : s\'arrêter au début de la section courante
                                    0.0
                            END AS final_position,
                            -- Déterminer quelle section utiliser
                            CASE
                                WHEN ps.pr_position + (:abscissa * ps.direction / ps.section_length) > 1.0
                                     AND np.identifiant_de_section IS NOT NULL THEN
                                    -- Utiliser la section suivante
                                    np.identifiant_de_section
                                ELSE
                                    -- Utiliser la section courante
                                    ps.identifiant_de_section
                            END AS target_section_id,
                            COALESCE(np.section_geometrie, ps.geometrie) AS target_geometrie,
                            COALESCE(np.section_length, ps.section_length) AS target_section_length,
                            -- L\'abscisse est hors borne quand la position n\'a pu être obtenue qu\'en la
                            -- ramenant à une extrémité de section (cas 1.0 / 0.0 / LEAST ci-dessus) :
                            -- la géométrie ne correspondrait pas au point demandé.
                            CASE
                                WHEN ps.pr_position + (:abscissa * ps.direction / ps.section_length) BETWEEN 0.0 AND 1.0 THEN FALSE
                                WHEN ps.pr_position + (:abscissa * ps.direction / ps.section_length) > 1.0
                                     AND np.identifiant_de_section IS NOT NULL
                                     AND np.pr_position + ((:abscissa * ps.direction - (1.0 - ps.pr_position) * ps.section_length) / np.section_length) <= 1.0 THEN FALSE
                                ELSE TRUE
                            END AS is_out_of_range
                        FROM pr_section AS ps
                        LEFT JOIN next_pr AS np ON ps.pr_position + (:abscissa * ps.direction / ps.section_length) > 1.0
                    )
                    SELECT ST_AsGeoJSON(
                        ST_Transform(
                            ST_LineInterpolatePoint(
                                ST_Transform(pc.target_geometrie, 2154),
                                pc.final_position
                            ),
                            4326
                        )
                    ) AS geom,
                    pc.pr_position,
                    pc.direction,
                    pc.abscissa_offset,
                    pc.raw_position,
                    pc.final_position,
                    pc.target_section_id,
                    pc.target_geometrie IS NOT NULL AS has_next_section,
                    pc.is_out_of_range
                    FROM position_calculation AS pc
                    ',
                    empty($departmentCode) ? '' : 'AND p.code_insee_du_departement = :departmentCode',
                ),
                [
                    'administrator' => $administrator,
                    'roadNumber' => $roadNumber,
                    'pointNumber' => $pointNumber,
                    'departmentCode' => $departmentCode,
                    'side' => $side,
                    'abscissa' => $abscissa,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Reference point query has failed', $exc);
        }

        if (!$row) {
            throw new GeocodingAddressNotFoundException(\sprintf('no result found for roadNumber="%s", administrator="%s", departmentCode="%s", pointNumber=%s', $roadNumber, $administrator, $departmentCode, $pointNumber));
        }

        if (empty($row['geom']) || \in_array($row['is_out_of_range'] ?? false, [true, 't', 1, '1'], true)) {
            throw new AbscissaOutOfRangeException($roadType);
        }

        $lonLat = json_decode($row['geom'], associative: true);
        $coordinates = $lonLat['coordinates'];

        // Coordinates can be a POINT [1, 2] or a MULTIPOINT [[1, 2], [3, 4]]
        if (\is_array($coordinates[0])) {
            return Coordinates::fromLonLat($coordinates[0][0], $coordinates[0][1]);
        }

        return Coordinates::fromLonLat($coordinates[0], $coordinates[1]);
    }

    public function findSides(string $administrator, string $roadNumber, ?string $departmentCode, string $pointNumber): array
    {
        $administrator = ucfirst($administrator);

        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                \sprintf(
                    'SELECT DISTINCT p.cote AS side
                    FROM point_de_repere AS p
                    WHERE p.gestionnaire = :gestionnaire
                    AND p.route = :route
                    AND p.numero = :numero
                    AND p.type_de_pr LIKE \'PR%%\'
                    %s
                    ',
                    empty($departmentCode) ? '' : 'AND p.code_insee_du_departement = :departmentCode',
                ),
                [
                    'route' => $roadNumber,
                    'gestionnaire' => $administrator,
                    'numero' => $pointNumber,
                    'departmentCode' => $departmentCode,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Sides query has failed', $exc);
        }

        $sides = [];

        foreach ($rows as $row) {
            $sides[] = $row['side'];
        }

        return $sides;
    }

    public function findIntersectingNamedStreets(string $roadBanId, string $cityCode): array
    {
        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT v.identifiant_voie_ban AS road_ban_id, v.nom_voie_ban AS road_name
                    FROM voie_nommee AS v
                    WHERE ST_Intersects(v.geometrie, (SELECT v2.geometrie FROM voie_nommee AS v2 WHERE v2.identifiant_voie_ban = :road_ban_id LIMIT 1))
                    AND LENGTH(v.identifiant_voie_ban) > 0
                    AND v.identifiant_voie_ban <> :road_ban_id
                    AND v.insee_commune = :city_code
                    GROUP BY v.identifiant_voie_ban, v.nom_voie_ban
                    ORDER BY road_name
                SQL,
                [
                    'road_ban_id' => $roadBanId,
                    'city_code' => $cityCode,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Intersecting road names query has failed', $exc);
        }

        $namedStreets = [];

        foreach ($rows as $row) {
            $namedStreets[] = [
                'roadBanId' => $row['road_ban_id'],
                'roadName' => $row['road_name'],
            ];
        }

        return $namedStreets;
    }

    public function computeIntersection(string $roadBanId, string $otherRoadBanId): Coordinates
    {
        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                \sprintf(
                    'SELECT
                        ST_X(ST_Centroid(ST_Intersection(v1.geometrie, v2.geometrie))) AS x,
                        ST_Y(ST_Centroid(ST_Intersection(v1.geometrie, v2.geometrie))) AS y
                    FROM voie_nommee AS v1, voie_nommee AS v2
                    WHERE v1.identifiant_voie_ban = :roadBanId
                    AND v2.identifiant_voie_ban = :otherRoadBanId
                    LIMIT 1
                    ',
                ),
                [
                    'roadBanId' => $roadBanId,
                    'otherRoadBanId' => $otherRoadBanId,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Intersecting road names query has failed', $exc);
        }

        if (!$rows) {
            $message = \sprintf('no intersection exists between roadBanId="%s" and otherRoadBanId="%s"', $roadBanId, $otherRoadBanId);
            throw new IntersectionGeocodingFailureException($message);
        }

        $x = $rows[0]['x'];
        $y = $rows[0]['y'];

        if (!$x || !$y) {
            $message = \sprintf(
                'no intersection found between roadBanId="%s" and otherRoadBanId="%s"',
                $roadBanId,
                $otherRoadBanId,
            );
            throw new IntersectionGeocodingFailureException($message);
        }

        return Coordinates::fromLonLat((float) $x, (float) $y);
    }

    public function findSectionsInArea(string $areaGeometry, array $excludeTypes = [], ?bool $clipToArea = false): string
    {
        $bdTopoExcludeTypes = [];

        foreach ($excludeTypes as $type) {
            $bdTopoExcludeTypes[] = match ($type) {
                $this::HIGHWAY => 'Type autoroutier',
                default => $type,
            };
        }

        try {
            // ST_GeomFromGeoJSON garantit un SRID 4326 même quand le GeoJSON n'a pas de membre
            // « crs » (un cast direct en geometry donnerait un SRID 0, incompatible avec la BD TOPO).
            $row = $this->bdtopo2025Connection->fetchAssociative(
                \sprintf(
                    'SELECT ST_AsGeoJSON(ST_Force2D(f_ST_NormalizeGeometryCollection(ST_Collect(%s)))) AS geom
                    FROM troncon_de_route AS t
                    WHERE ST_Intersects(t.geometrie, ST_GeomFromGeoJSON(:areaGeometry))
                    %s
                    ',
                    $clipToArea ? 'ST_Intersection(t.geometrie, ST_GeomFromGeoJSON(:areaGeometry))' : 't.geometrie',
                    \count($bdTopoExcludeTypes) > 0 ? 'AND t.nature NOT IN (:types)' : '',
                ),
                [
                    'areaGeometry' => $areaGeometry,
                    'types' => $bdTopoExcludeTypes,
                ],
                [
                    'types' => ArrayParameterType::STRING,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Sections in area query has failed', $exc);
        }

        if (!$row['geom']) {
            // No sections in area, return empty collection instead of null
            return '{"type":"GeometryCollection","geometries":[]}';
        }

        return $row['geom'];
    }

    public function findNearbyStreets(string $geometry, int $radiusMeters = 100, int $limit = 10): array
    {
        try {
            $rows = $this->bdtopo2025Connection->fetchAllAssociative(
                'WITH input AS (
                    SELECT ST_GeomFromGeoJSON(:geometry) AS geom
                )
                SELECT DISTINCT ON (v.identifiant_voie_ban)
                    v.nom_voie_ban AS road_name,
                    ST_Distance(v.geometrie::geography, input.geom::geography) AS distance
                FROM voie_nommee AS v, input
                WHERE v.geometrie && ST_Expand(input.geom, :radius_deg)
                AND ST_DWithin(v.geometrie::geography, input.geom::geography, :radius)
                AND LENGTH(v.identifiant_voie_ban) > 0
                ORDER BY v.identifiant_voie_ban, distance
                LIMIT :limit',
                [
                    'geometry' => $geometry,
                    'radius_deg' => $radiusMeters * 0.00001,
                    'radius' => $radiusMeters,
                    'limit' => $limit,
                ],
                [
                    'limit' => \Doctrine\DBAL\ParameterType::INTEGER,
                    'radius' => \Doctrine\DBAL\ParameterType::INTEGER,
                ],
            );
        } catch (\Exception $exc) {
            throw self::queryFailure('Nearby streets query has failed', $exc);
        }

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'roadName' => $row['road_name'],
                'distance' => round((float) $row['distance'], 1),
            ];
        }

        usort($results, fn ($a, $b) => $a['distance'] <=> $b['distance']);

        return $results;
    }

    private static function queryFailure(string $message, \Exception $exc): GeocodingFailureException
    {
        $message = \sprintf('%s: %s', $message, $exc->getMessage());

        return self::isUnavailable($exc)
            ? new GeocodingUnavailableException($message, previous: $exc)
            : new GeocodingFailureException($message, previous: $exc);
    }

    /**
     * Distingue une panne de la base BD TOPO (connexion, surcharge, timeout...) d'une erreur
     * de requête liée aux données transmises (ex. géométrie invalide).
     */
    private static function isUnavailable(\Exception $exc): bool
    {
        if ($exc instanceof ConnectionException || $exc instanceof RetryableException) {
            return true;
        }

        // Classes SQLSTATE : 08 (connexion), 53 (ressources insuffisantes), 57 (intervention opérateur, dont timeout)
        return $exc instanceof DriverException
            && \in_array(substr((string) $exc->getSQLState(), 0, 2), ['08', '53', '57'], true);
    }
}
