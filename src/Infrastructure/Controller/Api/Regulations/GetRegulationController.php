<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller\Api\Regulations;

use App\Application\CommandBusInterface;
use App\Application\Organization\Command\UpdateApiClientLastUsedAtCommand;
use App\Application\QueryBusInterface;
use App\Application\Regulation\Query\GetGeneralInfoQuery;
use App\Application\Regulation\Query\GetRegulationOrderRecordByIdentifierQuery;
use App\Application\Regulation\Query\GetStorageRegulationOrderQuery;
use App\Application\Regulation\Query\Measure\GetMeasuresQuery;
use App\Application\Regulation\View\GeneralInfoView;
use App\Application\Regulation\View\Measure\MeasureView;
use App\Application\StorageInterface;
use App\Domain\Regulation\Exception\RegulationOrderRecordNotFoundException;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\StorageRegulationOrder;
use App\Infrastructure\DTO\Regulation\RegulationApiView;
use App\Infrastructure\Security\User\OrganizationAwareUserInterface;
use OpenApi\Attributes as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class GetRegulationController
{
    public function __construct(
        private readonly QueryBusInterface $queryBus,
        private readonly CommandBusInterface $commandBus,
        private readonly Security $security,
        private readonly NormalizerInterface $normalizer,
        private readonly StorageInterface $storage,
    ) {
    }

    #[Route(
        '/api/regulations/{identifier}',
        name: 'api_regulations_get',
        methods: ['GET'],
        requirements: ['identifier' => '.+'],
    )]
    #[IsGranted('ROLE_API')]
    #[OA\Tag(name: 'Private')]
    #[OA\Get(
        summary: 'Récupérer un arrêté de circulation par son identifiant',
        description: <<<'DESCRIPTION'
            Retourne le détail complet d'un arrêté de circulation « regulation order » appartenant à
            l'organisation du client API authentifié.

            ### À quoi sert ce point d'accès ?
            Cette ressource permet à un système tiers de récupérer toutes les informations
            nécessaires pour afficher, exploiter ou rediffuser un arrêté : ses informations générales (titre,
            dates, catégorie), ses **mesures** (ce qui est réglementé) et leurs **localisations**
            (où la mesure s'applique) ainsi que leurs **périodes** d'application (quand la mesure s'applique).

            ### Authentification
            Cette route est privée : elle nécessite l'envoi des entêtes `X-Client-Id` et `X-Client-Secret`
            (clés API rattachées à une organisation). Seuls les arrêtés appartenant à cette organisation
            peuvent être lus, qu'ils soient en brouillon (`draft`) ou publiés (`published`).

            ### Paramètres
            - `identifier` (chemin) : identifiant métier de l'arrêté tel que défini par l'organisation
              (par ex. `F2025/001`). Les `/` sont autorisés.

            ### Format de la réponse
            Un objet JSON décrivant l'arrêté. Toutes les dates sont au format ISO 8601 (RFC 3339, par ex.
            `2025-10-09T08:00:00+00:00`). Le tableau `measures` contient zéro ou plusieurs mesures, chacune
            pouvant avoir plusieurs `locations` (segments de voirie concernés) et plusieurs `periods`
            (créneaux d'application).
            DESCRIPTION,
    )]
    #[OA\Parameter(
        name: 'identifier',
        in: 'path',
        required: true,
        description: "Identifiant métier de l'arrêté tel que saisi par l'organisation émettrice "
            . '(par ex. `F2025/001`). Les caractères `/` sont autorisés.',
        schema: new OA\Schema(type: 'string', example: 'F2025/001'),
    )]
    #[OA\Response(
        response: 200,
        description: 'Arrêté trouvé : détail complet renvoyé.',
        content: new OA\JsonContent(
            type: 'object',
            description: "Représentation complète d'un arrêté de circulation.",
            properties: [
                new OA\Property(
                    property: 'uuid',
                    type: 'string',
                    description: "Identifiant technique (UUID) de l'arrêté dans DiaLog. Permet de reconstituer "
                        . "l'URL publique de l'arrêté sur DiaLog : `https://dialog.beta.gouv.fr/regulations/{uuid}`.",
                    example: '123e4567-e89b-12d3-a456-426614174000',
                ),
                new OA\Property(
                    property: 'identifier',
                    type: 'string',
                    description: "Identifiant métier de l'arrêté, unique au sein de l'organisation émettrice.",
                    example: 'F2025/001',
                ),
                new OA\Property(
                    property: 'status',
                    type: 'string',
                    enum: ['draft', 'published'],
                    description: "Statut de l'arrêté : `draft` (brouillon, non encore publié, "
                        . 'visible uniquement de son organisation) ou `published` (publié et opposable, '
                        . 'diffusé publiquement).',
                    example: 'draft',
                ),
                new OA\Property(
                    property: 'category',
                    type: 'string',
                    enum: ['permanentRegulation', 'temporaryRegulation'],
                    description: "Nature de l'arrêté : `permanentRegulation` (réglementation permanente, "
                        . 'sans date de fin) ou `temporaryRegulation` (réglementation temporaire, '
                        . 'avec une période de validité bornée par `startDate` et `endDate`).',
                    example: 'temporaryRegulation',
                ),
                new OA\Property(
                    property: 'subject',
                    type: 'string',
                    nullable: true,
                    description: "Objet de l'arrêté. Valeurs possibles : "
                        . '`roadMaintenance` (travaux de voirie), `incident`, `event` (manifestation), '
                        . '`winterMaintenance` (viabilité hivernale), `zfe` (zone à faibles émissions), `permanentRegulation` (réglementation permanente), `other`. '
                        . 'Peut valoir `null`, notamment pour les arrêtés permanents saisis avant l\'ajout de `permanentRegulation`.',
                    example: 'roadMaintenance',
                ),
                new OA\Property(
                    property: 'otherCategoryText',
                    type: 'string',
                    nullable: true,
                    description: 'Texte libre précisant le motif lorsque `subject` vaut `other`. '
                        . '`null` dans tous les autres cas.',
                    example: null,
                ),
                new OA\Property(
                    property: 'title',
                    type: 'string',
                    description: "Titre lisible de l'arrêté tel que rédigé par l'organisation.",
                    example: 'Travaux de voirie rue Exemple',
                ),
                new OA\Property(
                    property: 'startDate',
                    type: 'string',
                    format: 'date-time',
                    nullable: true,
                    description: "Date et heure de début de validité de l'arrêté (ISO 8601). "
                        . 'Peut être `null` pour un arrêté permanent sans date de prise d\'effet renseignée.',
                    example: '2025-10-09T08:00:00+00:00',
                ),
                new OA\Property(
                    property: 'endDate',
                    type: 'string',
                    format: 'date-time',
                    nullable: true,
                    description: "Date et heure de fin de validité de l'arrêté (ISO 8601). "
                        . '`null` pour un arrêté permanent.',
                    example: '2025-10-15T18:00:00+00:00',
                ),
                new OA\Property(
                    property: 'documentUrl',
                    type: 'string',
                    nullable: true,
                    description: "URL du document original de l'arrêté (PDF ou autre) : fichier téléversé "
                        . "sur DiaLog, ou à défaut lien externe fourni par l'organisation. "
                        . "`null` si aucun document n'est associé à l'arrêté.",
                    example: 'https://storage.dialog.beta.gouv.fr/regulationOrder/123e4567/arrete.pdf',
                ),
                new OA\Property(
                    property: 'websiteUrl',
                    type: 'string',
                    nullable: true,
                    description: "Lien vers la page d'information de la collectivité sur sa zone à faibles émissions. "
                        . 'Renseigné uniquement pour un arrêté dont le `subject` vaut `zfe`, `null` sinon.',
                    example: 'https://www.metropole-rouen-normandie.fr/zfe',
                ),
                new OA\Property(
                    property: 'organization',
                    type: 'object',
                    description: "Organisation (collectivité, gestionnaire de voirie, etc.) émettrice de l'arrêté.",
                    properties: [
                        new OA\Property(
                            property: 'uuid',
                            type: 'string',
                            nullable: true,
                            description: "Identifiant unique (UUID v4) de l'organisation dans DiaLog.",
                            example: '123e4567-e89b-12d3-a456-426614174000',
                        ),
                        new OA\Property(
                            property: 'name',
                            type: 'string',
                            description: "Nom officiel de l'organisation émettrice.",
                            example: 'Ma collectivité',
                        ),
                    ],
                ),
                new OA\Property(
                    property: 'measures',
                    type: 'array',
                    description: "Liste des mesures de l'arrêté. Une mesure décrit *ce qui est réglementé* "
                        . '(ex. limitation de vitesse à 30 km/h), *où* cela s\'applique (`locations`) et '
                        . '*quand* cela s\'applique (`periods`).',
                    items: new OA\Items(
                        type: 'object',
                        properties: [
                            new OA\Property(
                                property: 'uuid',
                                type: 'string',
                                description: 'Identifiant unique (UUID v4) de la mesure.',
                                example: '123e4567-e89b-12d3-a456-426614174000',
                            ),
                            new OA\Property(
                                property: 'type',
                                type: 'string',
                                enum: ['alternateRoad', 'noOvertaking', 'noEntry', 'speedLimitation', 'parkingProhibited', 'oneWay'],
                                description: 'Type de mesure : `alternateRoad` (circulation alternée), '
                                    . '`noOvertaking` (interdiction de dépasser), `noEntry` (interdiction de circuler), '
                                    . '`speedLimitation` (limitation de vitesse), `parkingProhibited` '
                                    . '(stationnement interdit), `oneWay` (sens unique : la circulation '
                                    . 'n\'est autorisée que dans le sens donné par `direction`).',
                                example: 'speedLimitation',
                            ),
                            new OA\Property(
                                property: 'maxSpeed',
                                type: 'integer',
                                nullable: true,
                                description: 'Vitesse maximale autorisée en km/h. Renseigné uniquement '
                                    . 'lorsque `type` vaut `speedLimitation`, `null` sinon.',
                                example: 30,
                            ),
                            new OA\Property(
                                property: 'vehicleSet',
                                type: 'object',
                                nullable: true,
                                description: 'Catégories de véhicules concernées par la mesure. `null` si '
                                    . 'la mesure s\'applique à tous les véhicules sans distinction.',
                                properties: [
                                    new OA\Property(
                                        property: 'restrictedTypes',
                                        type: 'array',
                                        description: 'Types de véhicules visés par la restriction '
                                            . '(ex. `heavyGoodsVehicle`, `bus`, `motorcycle`...).',
                                        items: new OA\Items(type: 'string'),
                                    ),
                                    new OA\Property(
                                        property: 'exemptedTypes',
                                        type: 'array',
                                        description: 'Types de véhicules explicitement exemptés '
                                            . '(non concernés par la restriction).',
                                        items: new OA\Items(type: 'string'),
                                    ),
                                    new OA\Property(
                                        property: 'maxCharacteristics',
                                        type: 'array',
                                        description: 'Caractéristiques physiques maximales pour qu\'un '
                                            . 'véhicule soit concerné (ex. tonnage, longueur, hauteur).',
                                        items: new OA\Items(type: 'object'),
                                    ),
                                ],
                            ),
                            new OA\Property(
                                property: 'periods',
                                type: 'array',
                                description: 'Créneaux temporels d\'application de la mesure. En l\'absence '
                                    . 'de période, la mesure s\'applique sur toute la durée de validité de '
                                    . 'l\'arrêté (`startDate` → `endDate`).',
                                items: new OA\Items(
                                    type: 'object',
                                    properties: [
                                        new OA\Property(
                                            property: 'recurrenceType',
                                            type: 'string',
                                            enum: ['everyDay', 'certainDays'],
                                            description: 'Mode de récurrence : `everyDay` (tous les jours '
                                                . 'sur la plage `startDateTime` → `endDateTime`) ou '
                                                . '`certainDays` (uniquement certains jours de la semaine, '
                                                . 'voir `dailyRange`).',
                                            example: 'everyDay',
                                        ),
                                        new OA\Property(
                                            property: 'startDateTime',
                                            type: 'string',
                                            format: 'date-time',
                                            nullable: true,
                                            description: 'Date et heure de début de la période (ISO 8601).',
                                        ),
                                        new OA\Property(
                                            property: 'endDateTime',
                                            type: 'string',
                                            format: 'date-time',
                                            nullable: true,
                                            description: 'Date et heure de fin de la période (ISO 8601).',
                                        ),
                                        new OA\Property(
                                            property: 'dailyRange',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Restriction aux jours de la semaine concernés '
                                                . 'lorsque `recurrenceType` vaut `certainDays`.',
                                            properties: [
                                                new OA\Property(
                                                    property: 'dayRanges',
                                                    type: 'array',
                                                    description: 'Liste des jours actifs '
                                                        . '(ex. `monday`, `tuesday`, ...).',
                                                    items: new OA\Items(type: 'string'),
                                                ),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'timeSlots',
                                            type: 'array',
                                            description: 'Créneaux horaires journaliers d\'application '
                                                . '(ex. 08:00 → 18:00). Vide si la mesure s\'applique '
                                                . '24h/24 sur les jours retenus.',
                                            items: new OA\Items(
                                                type: 'object',
                                                properties: [
                                                    new OA\Property(property: 'startTime', type: 'string', format: 'date-time', nullable: true),
                                                    new OA\Property(property: 'endTime', type: 'string', format: 'date-time', nullable: true),
                                                ],
                                            ),
                                        ),
                                        new OA\Property(
                                            property: 'isPublicHolidaysExcluded',
                                            type: 'boolean',
                                            description: 'Vrai si la période ne s\'applique pas les jours fériés.',
                                        ),
                                        new OA\Property(
                                            property: 'excludedPublicHolidays',
                                            type: 'array',
                                            description: 'Jours fériés exclus de la période (AAAA-MM-JJ), parmi les jours '
                                                . 'd\'application. Pour une période sans date de fin, limités aux 12 prochains mois.',
                                            items: new OA\Items(type: 'string', format: 'date'),
                                        ),
                                    ],
                                ),
                            ),
                            new OA\Property(
                                property: 'locations',
                                type: 'array',
                                description: 'Emplacements géographiques sur lesquels la mesure s\'applique. '
                                    . 'Chaque emplacement est décrit selon son type de voirie (`roadType`) ; '
                                    . 'un seul des champs `namedStreet`, `numberedRoad`, `rawGeoJSON`, '
                                    . '`storageArea`, `zone` ou `wholeCity` est renseigné, les autres valent `null`.',
                                items: new OA\Items(
                                    type: 'object',
                                    properties: [
                                        new OA\Property(
                                            property: 'uuid',
                                            type: 'string',
                                            description: 'Identifiant unique (UUID v4) de la localisation.',
                                        ),
                                        new OA\Property(
                                            property: 'roadType',
                                            type: 'string',
                                            enum: ['lane', 'departmentalRoad', 'nationalRoad', 'rawGeoJSON', 'zone', 'wholeCity'],
                                            description: 'Type de voirie : `lane` (voie nommée en milieu '
                                                . 'urbain), `departmentalRoad` (route départementale), '
                                                . '`nationalRoad` (route nationale), `rawGeoJSON` '
                                                . '(géométrie GeoJSON brute fournie par l\'organisation), '
                                                . '`zone` (tracé de zone : les tronçons de rues couverts '
                                                . 'par le périmètre dessiné), `wholeCity` (toutes les '
                                                . 'voies d\'une commune).',
                                            example: 'lane',
                                        ),
                                        new OA\Property(
                                            property: 'namedStreet',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Voie nommée (rues, places, etc.). Renseigné '
                                                . 'lorsque `roadType` vaut `lane`.',
                                            properties: [
                                                new OA\Property(property: 'cityLabel', type: 'string', nullable: true, description: 'Commune de la voie.'),
                                                new OA\Property(property: 'roadName', type: 'string', nullable: true, description: 'Nom de la voie.'),
                                                new OA\Property(property: 'fromHouseNumber', type: 'string', nullable: true, description: 'Numéro de début (par ex. `12`, `12bis`).'),
                                                new OA\Property(property: 'fromRoadName', type: 'string', nullable: true, description: 'Nom de la voie transversale marquant le début (alternative à `fromHouseNumber`).'),
                                                new OA\Property(property: 'toHouseNumber', type: 'string', nullable: true, description: 'Numéro de fin.'),
                                                new OA\Property(property: 'toRoadName', type: 'string', nullable: true, description: 'Nom de la voie transversale marquant la fin.'),
                                                new OA\Property(
                                                    property: 'direction',
                                                    type: 'string',
                                                    enum: ['BOTH', 'A_TO_B', 'B_TO_A'],
                                                    nullable: true,
                                                    description: 'Sens de circulation concerné, relativement au point de début A '
                                                        . '(`fromHouseNumber` ou `fromRoadName`) et au point de fin B (`toHouseNumber` ou `toRoadName`) : '
                                                        . '`BOTH` (les deux sens), `A_TO_B` (de A vers B uniquement) ou `B_TO_A` (de B vers A uniquement).',
                                                    example: 'BOTH',
                                                ),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'numberedRoad',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Route numérotée. Renseigné lorsque `roadType` '
                                                . 'vaut `departmentalRoad` ou `nationalRoad`. Les PR, abscisses et côtés '
                                                . 'sont nuls lorsque la restriction porte sur la route entière du gestionnaire.',
                                            properties: [
                                                new OA\Property(property: 'administrator', type: 'string', nullable: true, description: 'Gestionnaire de la route.'),
                                                new OA\Property(property: 'roadNumber', type: 'string', nullable: true, description: 'Numéro de la route (ex. `D7`, `N118`).'),
                                                new OA\Property(property: 'fromPointNumber', type: 'string', nullable: true, description: 'Point de repère (PR) de début.'),
                                                new OA\Property(property: 'fromAbscissa', type: 'integer', nullable: true, description: 'Abscisse en mètres depuis le PR de début.'),
                                                new OA\Property(property: 'fromSide', type: 'string', nullable: true, description: 'Côté du PR de début (ex. `U` amont, `D` aval).'),
                                                new OA\Property(property: 'toPointNumber', type: 'string', nullable: true, description: 'Point de repère (PR) de fin.'),
                                                new OA\Property(property: 'toAbscissa', type: 'integer', nullable: true, description: 'Abscisse en mètres depuis le PR de fin.'),
                                                new OA\Property(property: 'toSide', type: 'string', nullable: true, description: 'Côté du PR de fin.'),
                                                new OA\Property(
                                                    property: 'direction',
                                                    type: 'string',
                                                    enum: ['BOTH', 'A_TO_B', 'B_TO_A'],
                                                    nullable: true,
                                                    description: 'Sens de circulation concerné, relativement au PR de début A '
                                                        . '(`fromPointNumber`) et au PR de fin B (`toPointNumber`) : '
                                                        . '`BOTH` (les deux sens), `A_TO_B` (de A vers B uniquement) ou `B_TO_A` (de B vers A uniquement).',
                                                    example: 'BOTH',
                                                ),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'rawGeoJSON',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Géométrie brute fournie par l\'organisation '
                                                . 'lorsque `roadType` vaut `rawGeoJSON` (la géométrie '
                                                . 'effective est exposée par le champ `geometry`).',
                                            properties: [
                                                new OA\Property(property: 'label', type: 'string', description: 'Libellé descriptif de la zone.'),
                                                new OA\Property(property: 'exceptions', type: 'array', description: 'Emprises exclues de la restriction (« Sauf... »).', items: new OA\Items(ref: '#/components/schemas/WholeCityExceptionView')),
                                                new OA\Property(
                                                    property: 'direction',
                                                    type: 'string',
                                                    enum: ['BOTH', 'A_TO_B', 'B_TO_A'],
                                                    description: 'Sens de circulation concerné, relativement au tracé : A est le premier point de la géométrie, B le dernier. '
                                                        . '`BOTH` (les deux sens), `A_TO_B` ou `B_TO_A`.',
                                                    example: 'BOTH',
                                                ),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'storageArea',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Aire de stockage associée (utilisée pour les '
                                                . 'arrêtés de circulation alternée notamment).',
                                            properties: [
                                                new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Description libre de l\'aire de stockage.'),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'zone',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Tracé de zone. Renseigné lorsque `roadType` vaut '
                                                . '`zone`. Les tronçons de rues couverts par le périmètre '
                                                . 'dessiné sont exposés par le champ `geometry`.',
                                            properties: [
                                                new OA\Property(property: 'label', type: 'string', description: 'Libellé descriptif de la zone.', example: 'Quartier des Docks'),
                                                new OA\Property(property: 'exceptions', type: 'array', description: 'Emprises exclues de la restriction (« Sauf... »).', items: new OA\Items(ref: '#/components/schemas/WholeCityExceptionView')),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'wholeCity',
                                            type: 'object',
                                            nullable: true,
                                            description: 'Ville entière. Renseigné lorsque `roadType` vaut '
                                                . '`wholeCity` : la restriction s\'applique à toutes les '
                                                . 'voies de la commune, sauf les emprises listées dans '
                                                . '`exceptions`.',
                                            properties: [
                                                new OA\Property(property: 'cityCode', type: 'string', nullable: true, description: 'Code INSEE de la commune.', example: '93070'),
                                                new OA\Property(property: 'cityLabel', type: 'string', nullable: true, example: 'Saint-Ouen-sur-Seine'),
                                                new OA\Property(property: 'exceptions', type: 'array', description: 'Emprises exclues de la restriction (« Sauf... »).', items: new OA\Items(ref: '#/components/schemas/WholeCityExceptionView')),
                                            ],
                                        ),
                                        new OA\Property(
                                            property: 'geometry',
                                            type: 'string',
                                            nullable: true,
                                            description: 'Géométrie effective de la localisation, '
                                                . 'sérialisée en GeoJSON (chaîne JSON). Permet à un '
                                                . 'consommateur d\'afficher la zone sur une carte sans '
                                                . 'avoir à résoudre lui-même les références de voirie. '
                                                . 'Pour un tracé de zone (`roadType` = `zone`), contient '
                                                . 'l\'ensemble des tronçons de rues couverts par le '
                                                . 'périmètre dessiné.',
                                        ),
                                    ],
                                ),
                            ),
                        ],
                    ),
                ),
            ],
        ),
    )]
    #[OA\Response(
        response: 401,
        description: 'Authentification manquante ou invalide. '
            . 'Vérifier les entêtes `X-Client-Id` et `X-Client-Secret`.',
        content: new OA\JsonContent(
            type: 'object',
            properties: [
                new OA\Property(property: 'message', type: 'string', example: 'Unauthorized'),
            ],
        ),
    )]
    #[OA\Response(
        response: 404,
        description: "Aucun arrêté avec cet `identifier` n'existe pour l'organisation du client API authentifié.",
        content: new OA\JsonContent(
            type: 'object',
            properties: [
                new OA\Property(property: 'status', type: 'integer', example: 404),
                new OA\Property(property: 'detail', type: 'string', example: 'Not Found'),
            ],
        ),
    )]
    public function __invoke(string $identifier): JsonResponse
    {
        /** @var OrganizationAwareUserInterface $user */
        $user = $this->security->getUser();

        try {
            /** @var RegulationOrderRecord $regulationOrderRecord */
            $regulationOrderRecord = $this->queryBus->handle(
                new GetRegulationOrderRecordByIdentifierQuery($identifier, $user->getOrganization()),
            );
        } catch (RegulationOrderRecordNotFoundException) {
            return new JsonResponse([
                'status' => Response::HTTP_NOT_FOUND,
                'detail' => 'Not Found',
            ], Response::HTTP_NOT_FOUND);
        }

        /** @var GeneralInfoView $generalInfo */
        $generalInfo = $this->queryBus->handle(new GetGeneralInfoQuery($regulationOrderRecord->getUuid()));

        /** @var MeasureView[] $measures */
        $measures = $this->queryBus->handle(new GetMeasuresQuery($regulationOrderRecord->getUuid()));

        /** @var ?StorageRegulationOrder $storageRegulationOrder */
        $storageRegulationOrder = $this->queryBus->handle(
            new GetStorageRegulationOrderQuery($regulationOrderRecord->getRegulationOrder()),
        );

        // Document original de l'arrêté : fichier téléversé sur DiaLog en priorité,
        // sinon URL externe fournie par l'organisation.
        $documentUrl = $storageRegulationOrder?->getPath()
            ? $this->storage->getUrl($storageRegulationOrder->getPath())
            : $storageRegulationOrder?->getUrl();

        $this->commandBus->handle(new UpdateApiClientLastUsedAtCommand($user->getUserIdentifier()));

        return new JsonResponse(
            $this->normalizer->normalize(
                RegulationApiView::fromViews($generalInfo, $measures, $documentUrl),
                'json',
                [DateTimeNormalizer::FORMAT_KEY => \DateTimeInterface::ATOM],
            ),
            Response::HTTP_OK,
        );
    }
}
