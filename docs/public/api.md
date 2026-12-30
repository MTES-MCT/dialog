# API DiaLog

> Cette API est en **bêta** et en cours de construction. Vos retours nous permettent de la fiabiliser et d’ajuster le schéma si nécessaire.

Cette page décrit l’API publique de DiaLog, qui expose des endpoints d’écriture (création d’arrêtés) et de lecture (exports). Elle s’adresse aux organismes et collectivités souhaitant intégrer des arrêtés de circulation dans DiaLog via un échange machine-à-machine.

## Authentification

L’API utilise une authentification par en-têtes HTTP spécifiques. Ces identifiants sont délivrés par l’équipe DiaLog.

- X-Client-Id: identifiant client
- X-Client-Secret: secret client

L’authentification est requise pour les endpoints suivants :

- POST `/api/regulations` (création d'un arrêté)
- PUT `/api/regulations/publish/{identifier}` (publication d'un arrêté existant)
- POST `/api/regulations/{identifier}/storage` (ajout ou mise à jour de l'arrêté officiel)
- DELETE `/api/regulations/{identifier}` (suppression d'un arrêté)
- GET `/api/organization/identifiers` (récupération des identifiants déjà utilisés par votre organisation)
- POST `/api/nearby-streets` (recherche de rues à proximité d'une géométrie)
- POST `/api/locations/check` (vérification d'une localisation avant création d'un arrêté)

Les exports (lecture) via GET (`/api/regulations/datex.xml`, `/api/regulations/cifs.xml` et `/api/stats`) restent publics et ne nécessitent pas d'authentification.

## Documentation OpenAPI

- Documentation JSON: `/api/doc.json`
- Client intégré (Swagger UI): `/api/doc`

## Endpoints

### Créer un arrêté

- Méthode: POST
- URL: `/api/regulations`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Corps: JSON
- Réponses: 201, 400, 401, 422

#### Schéma du corps JSON

Le schéma exact (champs, contraintes, champs requis) est susceptible d’évoluer. Veuillez vous référer à la documentation OpenAPI disponible sur `/api/doc` pour la définition à jour.

Ci-dessous, un récapitulatif des champs acceptés aujourd’hui:

- `identifier` (string, max 60) — identifiant d’arrêté, ex: `F2025/001`
- `category` (string) — catégorie de l’arrêté: `temporaryRegulation` | `permanentRegulation`
- `subject` (string, nullable) — sujet: `roadMaintenance` | `incident` | `event` | `winterMaintenance` | `zfe` | `permanentRegulation` | `other`. Voir « Arrêté de zone à faibles émissions (ZFE) » pour les contraintes propres à `zfe`.
- `otherCategoryText` (string, nullable, max 100)
- `title` (string, max 255)
- `websiteUrl` (string, nullable, max 255) — lien vers la page d'information de la collectivité ; pris en compte uniquement si `subject` vaut `zfe`
- `measures` (array<object>, nullable)
  - `type` (string) — enum: `alternateRoad` | `noEntry` | `speedLimitation` | `parkingProhibited`
  - `maxSpeed` (integer, nullable) — requis uniquement si `type = speedLimitation`
  - `createdAt` (string, date-time ISO, nullable)
  - `vehicleSet` (object, nullable)
    - `allVehicles` (boolean, nullable)
    - `restrictedTypes` (string[], nullable) — valeurs autorisées: voir enum ci-dessous
    - `exemptedTypes` (string[], nullable) — valeurs autorisées: voir enum ci-dessous
    - `otherRestrictedTypeText` (string, nullable)
    - `otherExemptedTypeText` (string, nullable)
    - `heavyweightMaxWeight` (number, nullable) - valeurs autorisées : `3.5`, `7.5`, `12`, `19`, `26`, `32`, `44`
    - `maxWidth` (number, nullable)
    - `maxLength` (number, nullable)
    - `maxHeight` (number, nullable)
    - `critairTypes` (string[], nullable) — valeurs: `critair0` (ex. VE), `critair1`, `critair2`, `critair3`, `critair4`, `critair5`
- `periods` (array<object>, nullable)
  - `startDate` (string, date-time ISO) — **obligatoire** (ex. date de publication pour un arrêté permanent)
  - `startTime` (string, date-time ISO, nullable) — requis si `isPermanent = false`
  - `endDate` (string, date-time ISO, nullable) — requis si `isPermanent = false` ; à omettre si période permanente
  - `endTime` (string, date-time ISO, nullable) — requis si `isPermanent = false` ; à omettre si période permanente
  - `recurrenceType` (string) — enum: `everyDay` | `certainDays` — **obligatoire**
  - `isPermanent` (boolean, nullable) — **à mettre à `true` dans chaque période** pour un arrêté permanent (sans date de fin) ; si absent ou `false`, `endDate` et `endTime` sont requis
  - `isPublicHolidaysExcluded` (boolean, nullable, défaut `false`) — exception « sauf jours fériés » : la période ne s'applique pas les jours fériés (jours fériés nationaux, plus le Vendredi saint et le 26 décembre pour les organisations de Moselle, du Bas-Rhin et du Haut-Rhin)
  - `dailyRange` (object, nullable)
    - `applicableDays` (string[], nullable) — enum: `monday` | `tuesday` | `wednesday` | `thursday` | `friday` | `saturday` | `sunday`
  - `timeSlots` (array<object>, nullable)
    - `startTime` (string, date-time ISO, nullable)
    - `endTime` (string, date-time ISO, nullable)
  - `locations` (array<object>, nullable)
    - `roadType` (string) — enum: `lane` | `departmentalRoad` | `nationalRoad` | `rawGeoJSON` | `zone` | `wholeCity`
    - `namedStreet` (object, nullable) — utilisé avec `roadType = lane`
      - `cityCode` (string, nullable) — code INSEE de la commune
      - `cityLabel`, `roadName` (string, nullable)
      - `fromPointType` (string, nullable) - enum : `houseNumber` | `intersection`
      - `fromHouseNumber`, `fromRoadName` (string, nullable)
      - `toPointType` (string, nullable) - enum : `houseNumber` | `intersection`
      - `toHouseNumber`, `toRoadName` (string, nullable)
      - si un point de début est renseigné, un point de fin est obligatoire (et inversement) ; sans aucun des deux, toute la voie est prise
      - `direction` (string, nullable) — enum: `BOTH` | `A_TO_B` | `B_TO_A`, relatif aux points de début (A) et de fin (B). Pour une voie entière (sans points), A est l'extrémité la plus à l'ouest de la voie et B l'extrémité opposée ; `BOTH` par défaut
    - `departmentalRoad` (object, nullable) — utilisé avec `roadType = departmentalRoad`
      - `administrator`, `roadNumber`, `fromDepartmentCode`, `fromPointNumber`, `toDepartmentCode`, `toPointNumber` (string, nullable)
      - `fromAbscissa`, `toAbscissa` (integer ≥ 0, nullable, 0 par défaut) — distance en mètres depuis le PR ; une abscisse qui dépasse la route est refusée (erreur 400)
      - `fromSide`, `toSide` (string, obligatoires) — enum : `U` | `D` | `G`
      - `direction` (string, nullable) — enum: `BOTH` | `A_TO_B` | `B_TO_A`
    - `nationalRoad` (object, nullable) — utilisé avec `roadType = nationalRoad`
      - mêmes champs que `departmentalRoad`
    - `rawGeoJSON` (object, nullable) — utilisé avec `roadType = rawGeoJSON`
      - `label` (string, nullable)
      - `geometry` (string GeoJSON, nullable)
      - `direction` (string, nullable) — enum: `BOTH` | `A_TO_B` | `B_TO_A`, relatif au tracé : A est le premier point de la géométrie, B le dernier ; `BOTH` par défaut
      - `exceptions` (array<object>, nullable) — voir « Exceptions » ci-dessous
    - `zone` (object, nullable) — utilisé avec `roadType = zone`
      - `label` (string, nullable)
      - `geometry` (string GeoJSON, nullable) — `Polygon` ou `MultiPolygon` délimitant la zone (autre type : erreur 422) ; les tronçons de rues couverts sont calculés automatiquement (une zone sans rue est refusée, erreur 400)
      - `exceptions` (array<object>, nullable) — voir « Exceptions » ci-dessous
    - `wholeCity` (object, nullable) — utilisé avec `roadType = wholeCity` : la restriction s'applique à toutes les voies de la commune
      - `cityCode` (string, nullable) — code INSEE de la commune
      - `cityLabel` (string, nullable)
      - `exceptions` (array<object>, nullable) — voir « Exceptions » ci-dessous

##### Exceptions (« Sauf... »)

Les localisations `wholeCity`, `zone` et `rawGeoJSON` acceptent une liste `exceptions` :
des emprises **exclues** de la restriction, soustraites de sa géométrie. Chaque exception
porte un `roadType` (`lane` | `departmentalRoad` | `nationalRoad` | `rawGeoJSON` | `zone`)
et le sous-objet du même nom, avec les mêmes champs que la localisation correspondante :

- `roadType = lane` → `namedStreet` (voie entière ou tronçon). Pour une exception de
  `wholeCity`, `cityCode`/`cityLabel` sont hérités de la commune de la localisation
  s'ils sont omis.
- `roadType = departmentalRoad` ou `nationalRoad` → `departmentalRoad`/`nationalRoad`
  (gestionnaire, numéro de route et PR de début/fin requis).
- `roadType = zone` → `zone` (polygone GeoJSON ; les rues couvertes sont exclues).
- `roadType = rawGeoJSON` → `rawGeoJSON` (géométrie soustraite telle quelle).

Les exceptions imbriquées (champ `exceptions` d'un sous-objet `zone` ou `rawGeoJSON`
d'une exception) sont ignorées. Une exception incomplète est ignorée silencieusement.

##### Enums détaillés

- `measures[*].type` (MeasureTypeEnum): `alternateRoad`, `noEntry`, `speedLimitation`, `parkingProhibited`
- `locations[*].roadType` (RoadTypeEnum): `lane`, `departmentalRoad`, `nationalRoad`, `rawGeoJSON`, `zone`, `wholeCity`
- `exceptions[*].roadType` (RoadTypeEnum, sous-ensemble): `lane`, `departmentalRoad`, `nationalRoad`, `rawGeoJSON`, `zone`
- `namedStreet.direction`, `departmentalRoad.direction`, `nationalRoad.direction`, `rawGeoJSON.direction` (DirectionEnum): `BOTH`, `A_TO_B`, `B_TO_A`
- `periods[*].recurrenceType`, `dailyRange.recurrenceType` (PeriodRecurrenceTypeEnum): `everyDay`, `certainDays`
- `dailyRange.applicableDays` (ApplicableDayEnum): `monday`, `tuesday`, `wednesday`, `thursday`, `friday`, `saturday`, `sunday`
- `vehicleSet.restrictedTypes` / `vehicleSet.exemptedTypes` (VehicleTypeEnum, sous-ensembles):
  - Restreints possibles: `heavyGoodsVehicle`, `dimensions`, `critair`, `hazardousMaterials`, `passengerCar` (véhicules particuliers), `lightCommercialVehicle` (véhicules utilitaires légers), `bus` (autobus et autocars), `motorcycle` (2, 3, 4 roues à moteur), `other`
  - Exemptés possibles: `commercial`, `emergencyServices`, `bicycle`, `pedestrians`, `taxi`, `carSharing`, `roadMaintenanceOrConstruction`, `cityLogistics`, `police`, `desserteLocale`, `localResident`, `military` (véhicules du ministère de la Défense), `lowEmissionPublicTransport` (transports en commun à faibles émissions), `disabledWithPermit` (titulaires de la carte mobilité inclusion stationnement), `zfePass` (Pass ZFE), `other`
- `vehicleSet.critairTypes` (CritairEnum): `critair0` (ex. VE), `critair1`, `critair2`, `critair3`, `critair4`, `critair5`

#### Exemple de requête (complet)

```json
{
  "identifier": "F2025/001",
  "category": "temporaryRegulation",
  "subject": "roadMaintenance",
  "title": "Travaux",
  "measures": [
    {
      "type": "speedLimitation",
      "maxSpeed": 30,
      "createdAt": "2025-10-09T08:00:00Z",
      "vehicleSet": {
        "allVehicles": false,
        "restrictedTypes": ["heavyGoodsVehicle","dimensions","critair"],
        "exemptedTypes": ["emergencyServices","roadMaintenanceOrConstruction"],
        "heavyweightMaxWeight": 3.5,
        "maxWidth": 2.1,
        "maxLength": 7.5,
        "maxHeight": 3.0,
        "critairTypes": ["critair4","critair5"]
      },
      "periods": [
        {
          "startDate": "2025-10-10T00:00:00Z",
          "startTime": "2025-10-10T08:00:00Z",
          "endDate": "2025-10-20T00:00:00Z",
          "endTime": "2025-10-20T18:00:00Z",
          "recurrenceType": "certainDays",
          "isPermanent": false,
          "dailyRange": {
            "recurrenceType": "certainDays",
            "applicableDays": ["monday","tuesday","wednesday"]
          },
          "timeSlots": [
            { "startTime": "2025-10-10T08:00:00Z", "endTime": "2025-10-10T12:00:00Z" },
            { "startTime": "2025-10-10T14:00:00Z", "endTime": "2025-10-10T18:00:00Z" }
          ]
        }
      ],
      "locations": [
        {
          "roadType": "lane",
          "namedStreet": {
          "cityCode": "75056", // code INSEE
            "cityLabel": "Paris",
            "roadName": "Rue Exemple",
            "fromPointType": "houseNumber",
            "fromHouseNumber": "10",
            "toPointType": "houseNumber",
            "toHouseNumber": "20",
            "direction": "BOTH"
          }
        }
      ]
    }
  ]
}
```

#### Exemple : ville entière avec exceptions (« Sauf... »)

Restriction sur toute la commune, sauf une voie entière et une section de route départementale :

```json
{
  "identifier": "F2025/VILLE-001",
  "category": "temporaryRegulation",
  "title": "Circulation interdite dans toute la commune",
  "measures": [
    {
      "type": "noEntry",
      "vehicleSet": { "allVehicles": true },
      "periods": [
        { "startDate": "2025-10-10T00:00:00Z", "startTime": "2025-10-10T08:00:00Z", "endDate": "2025-10-20T00:00:00Z", "endTime": "2025-10-20T18:00:00Z", "recurrenceType": "everyDay" }
      ],
      "locations": [
        {
          "roadType": "wholeCity",
          "wholeCity": {
            "cityCode": "93070",
            "cityLabel": "Saint-Ouen-sur-Seine",
            "exceptions": [
              {
                "roadType": "lane",
                "namedStreet": { "roadName": "Rue Ardoin" }
              },
              {
                "roadType": "departmentalRoad",
                "departmentalRoad": {
                  "administrator": "Seine-Saint-Denis",
                  "roadNumber": "D22",
                  "fromPointNumber": "1",
                  "fromSide": "D",
                  "toPointNumber": "2",
                  "toSide": "D"
                }
              }
            ]
          }
        }
      ]
    }
  ]
}
```

#### Arrêté de zone à faibles émissions (ZFE)

Un arrêté dont le `subject` vaut `zfe` obéit à des contraintes supplémentaires. Une requête qui ne les respecte pas est refusée (`422`) :

- `category` vaut obligatoirement `temporaryRegulation` ;
- le `type` de chaque mesure vaut `noEntry` (circulation interdite) ou `parkingProhibited` (stationnement interdit) ;
- le `roadType` de chaque localisation vaut `wholeCity` (ville entière) ou `zone` (périmètre tracé) ;
- chaque mesure précise les catégories Crit'Air concernées : `vehicleSet.allVehicles` vaut `false`, `vehicleSet.restrictedTypes` contient `critair` et `vehicleSet.critairTypes` n'est pas vide ;
- `vehicleSet.restrictedTypes` peut limiter la mesure à certaines catégories de véhicules : `passengerCar`, `lightCommercialVehicle`, `heavyGoodsVehicle` (avec `heavyweightMaxWeight`, `3.5` pour un poids-lourd), `bus`, `motorcycle`, `other`. Les types `dimensions` et `hazardousMaterials` sont refusés ;
- `vehicleSet.exemptedTypes` n'admet que les dérogations propres aux ZFE : `military`, `emergencyServices` (véhicules d'intérêt général), `lowEmissionPublicTransport`, `disabledWithPermit`, `zfePass` et `other` (avec `otherExemptedTypeText`).

Une mesure ZFE s'applique aux véhicules qui ont l'une des catégories Crit'Air indiquées **et**, si des catégories de véhicules sont précisées, appartiennent à l'une d'elles. L'export DATEX II l'exprime par un `ConditionSet` en `and` regroupant les deux listes.

Le champ `websiteUrl` de l'arrêté permet d'indiquer la page d'information de la collectivité sur sa ZFE.

#### Exemple : arrêté permanent (sans date de fin)

Pour un arrêté permanent (`category: "permanentRegulation"`), il faut **indiquer `"isPermanent": true` dans chaque période** (dans chaque mesure). Les champs `endDate` et `endTime` ne doivent pas être envoyés (ou peuvent être omis) pour ces périodes. Exemple minimal :

```json
{
  "identifier": "F2025/PERM-001",
  "category": "permanentRegulation",
  "title": "Interdiction de stationnement - Rue Exemple",
  "measures": [
    {
      "type": "parkingProhibited",
      "periods": [
        {
          "startDate": "2025-02-01T00:00:00Z",
          "recurrenceType": "everyDay",
          "isPermanent": true
        }
      ],
      "locations": [ { "roadType": "lane", "namedStreet": { ... } } ]
    }
  ]
}
```

#### Exemple de requête

Voir `/api/doc` pour le schéma à jour du corps JSON. Exemple d’appel générique:

```bash
curl -X POST \
  'https://dialog.beta.gouv.fr/api/regulations' \
  -H 'Content-Type: application/json' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET' \
  --data-binary @payload.json
```

#### Réponses

- 201 Création réussie

```json
{
  "message": "Regulation 123e4567-e89b-12d3-a456-426614174000 created"
}
```

- 400 Erreur métier (géocodage / périmètre géographique)

```json
{
  "status": 400,
  "detail": "Le géocodage de la voie a échoué."
}
```

- 401 Non authentifié / identifiants invalides

```json
{
  "message": "Unauthorized"
}
```

- 422 Erreur de validation

Lorsque des erreurs de validation surviennent, la réponse a la structure suivante:

```json
{
  "status": 422,
  "detail": "Validation failed",
  "violations": [
    {
      "propertyPath": "title",
      "title": "Cette valeur ne doit pas être vide.",
      "parameters": {}
    }
  ]
}
```

Remarques:
- Les erreurs métier (code 400) incluent notamment: échec de géocodage de voie, rues non en intersection, abscisse hors plage, échec de géocodage de route numérotée, impossibilité d'intervention de l'organisation sur la géométrie.
- Les erreurs de validation (code 422) concernent les contraintes de format et de cohérence des données.

Exemples d'erreurs métier (400):
- Géocodage de voie échoué: `"La géolocalisation de la voie entre ces points a échoué. Veuillez vérifier que ces points existent et appartiennent bien à une même chaussée."`
- Rues non en intersection: `"Les deux rues spécifiées ne sont pas en intersection. Veuillez vérifier que les rues se croisent bien."` — renvoyée lorsque `fromPointType` ou `toPointType` vaut `intersection` et que les deux rues ne se croisent pas physiquement.

### Publier un arrêté existant

- Méthode: PUT
- URL: `/api/regulations/publish/{identifier}`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Corps: aucun
- Réponses: 200, 400, 401, 404

Ce endpoint publie un arrêté déjà créé (statut `draft`). Il applique les mêmes règles métier que l'interface: au moins une mesure, données complètes, etc.

L'identifiant utilisé dans l'URL correspond à l'identifiant de l'arrêté (ex: `F2025/001`), qui est unique au sein de votre organisation.

#### Exemple de requête

```bash
curl -X PUT \
  'https://dialog.beta.gouv.fr/api/regulations/publish/F2025/001' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET'
```

> **Note:** L'identifiant est placé à la fin de l'URL, ce qui permet d'utiliser des caractères spéciaux comme `/` sans encodage.

#### Exemples de réponses

- 200 OK

```json
{
  "identifier": "F2025/001",
  "status": "published"
}
```

- 400 Publication impossible (ex. aucune mesure)

```json
{
  "status": 400,
  "detail": "L'arrêté ne peut pas être publié."
}
```

- 404 Arrêté inexistant ou n'appartenant pas à votre organisation

```json
{
  "status": 404,
  "detail": "Not Found"
}
```

Remarques :
- Seuls les arrêtés appartenant à l’organisation liée aux identifiants API peuvent être publiés.
- Si l'arrêté n'existe pas ou appartient à une autre organisation, une erreur 404 est retournée.
- Si la publication échoue (erreur 400), corrigez les données via l'interface avant de relancer l'appel.

### Supprimer un arrêté

- Méthode: DELETE
- URL: `/api/regulations/{identifier}`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Corps: aucun
- Réponses: 204, 401, 403, 404

Ce endpoint supprime définitivement un arrêté existant. L'identifiant utilisé dans l'URL correspond à l'identifiant de l'arrêté (ex: `F2025/001`), qui est unique au sein de votre organisation.

#### Exemple de requête

```bash
curl -X DELETE \
  'https://dialog.beta.gouv.fr/api/regulations/F2025/001' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET'
```

> **Note:** L'identifiant est placé à la fin de l'URL, ce qui permet d'utiliser des caractères spéciaux comme `/` sans encodage.

#### Exemples de réponses

- 204 No Content (suppression réussie)

Aucun corps de réponse n'est retourné.

- 403 Suppression impossible

```json
{
  "status": 403,
  "detail": "L'arrêté ne peut pas être supprimé."
}
```

- 404 Arrêté inexistant ou n'appartenant pas à votre organisation

```json
{
  "status": 404,
  "detail": "Not Found"
}
```

Remarques :
- Seuls les arrêtés appartenant à l'organisation liée aux identifiants API peuvent être supprimés.
- Si l'arrêté n'existe pas ou appartient à une autre organisation, une erreur 404 est retournée.
- La suppression est définitive et irréversible.

### Joindre l'arrêté officiel à un arrêté existant

- Méthode: POST
- URL: `/api/regulations/{identifier}/storage`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Corps: `multipart/form-data`
- Réponses: 200, 201, 401, 404, 422

Ce endpoint permet de joindre l'arrêté officiel à un arrêté existant. Vous devez fournir **soit** un fichier (champ `file`), **soit** une URL (champ `url`), mais pas les deux. Si l'arrêté possède déjà un document attaché, il est remplacé (réponse `200`) ; sinon il est créé (réponse `201`).

L'identifiant utilisé dans l'URL correspond à l'identifiant de l'arrêté (ex: `F2025/001`), qui est unique au sein de votre organisation.

#### Schéma du corps (multipart/form-data)

- `file` (binary, optionnel) — document de l'arrêté officiel. Formats acceptés : `pdf`, `docx`, `odt`, `jpg`. Taille maximale : 5 Mo.
- `url` (string, optionnel) — URL HTTPS pointant vers l'arrêté officiel.
- `title` (string, optionnel) — titre du document, max 30 caractères. **Obligatoire** lorsque `url` est fourni.

> `file` et `url` sont mutuellement exclusifs : un seul des deux doit être présent.

#### Exemple de requête (fichier)

```bash
curl -X POST \
  'https://dialog.beta.gouv.fr/api/regulations/F2025/001/storage' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET' \
  -F 'file=@arrete.pdf' \
  -F 'title=Arrêté municipal'
```

#### Exemple de requête (URL)

```bash
curl -X POST \
  'https://dialog.beta.gouv.fr/api/regulations/F2025/001/storage' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET' \
  -F 'url=https://example.com/arrete.pdf' \
  -F 'title=Arrêté municipal'
```

#### Exemples de réponses

- 201 Document attaché

```json
{
  "identifier": "F2025/001",
  "url": null,
  "title": "Arrêté municipal",
  "mimeType": "PDF",
  "fileSize": 248
}
```

- 200 Document mis à jour (un document existait déjà)

```json
{
  "identifier": "F2025/001",
  "url": "https://example.com/arrete.pdf",
  "title": "Arrêté municipal",
  "mimeType": null,
  "fileSize": null
}
```

- 404 Arrêté inexistant ou n'appartenant pas à votre organisation

```json
{
  "status": 404,
  "detail": "Not Found"
}
```

- 422 Erreur de validation (fichier trop gros, mauvais format, `file` et `url` simultanés, etc.)

```json
{
  "status": 422,
  "detail": "Validation failed",
  "violations": [
    {
      "propertyPath": "file",
      "title": "Le fichier est trop volumineux."
    }
  ]
}
```

Remarques :
- `mimeType` est exposé sous une forme lisible (`PDF`, `DOCX`, `DOC`, `ODT`, `JPG`).
- `fileSize` est exprimé en kilo-octets (Ko).
- Les champs `mimeType` et `fileSize` ne sont renseignés que pour le mode `file`.
- Lorsque l'on bascule d'un fichier vers une URL (ou inversement), l'ancien fichier est automatiquement supprimé du stockage.

### Lister les identifiants existants de son organisation

- Méthode: GET
- URL: `/api/organization/identifiers`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Réponse: JSON contenant la liste des identifiants déjà utilisés par votre organisation, triés par ordre alphabétique.

#### Exemple de réponse

```json
{
  "identifiers": [
    "117374#24-A-0473",
    "F/CIFS/2023",
    "FO1/2023"
  ]
}
```

Cet endpoint est utile pour vérifier rapidement la disponibilité d’un identifiant avant la création d’un nouvel arrêté. Seuls les arrêtés appartenant à l’organisation associée à vos identifiants API sont renvoyés.

### Rechercher les rues à proximité d'une géométrie

- Méthode: POST
- URL: `/api/nearby-streets`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Corps: JSON
- Réponses: 200, 400, 401, 404, 500

Ce endpoint retourne les rues situées à proximité d'une géométrie GeoJSON donnée. Il est utile pour identifier les voies concernées par un arrêté à partir d'un point ou d'une géométrie.

#### Schéma du corps JSON

- `geometry` (object, **obligatoire**) — Géométrie GeoJSON (ex: `{"type": "Point", "coordinates": [2.35, 48.85]}`)
- `radius` (integer, optionnel, défaut `100`) — Rayon de recherche en mètres (max 500)
- `limit` (integer, optionnel, défaut `10`) — Nombre maximum de résultats (max 50)

#### Exemple de requête

```bash
curl -X POST \
  'https://dialog.beta.gouv.fr/api/nearby-streets' \
  -H 'Content-Type: application/json' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET' \
  -d '{
    "geometry": {"type": "Point", "coordinates": [2.352222, 48.856614]},
    "radius": 100,
    "limit": 5
  }'
```

#### Réponses

- 200 Liste des rues à proximité

```json
[
  {
    "roadName": "Rue de Rivoli",
    "distance": 12.3
  },
  {
    "roadName": "Rue Saint-Honoré",
    "distance": 45.7
  }
]
```

- 400 Requête invalide

```json
{
  "error": "GeoJSON geometry required"
}
```

Erreurs possibles:
- `Invalid JSON body`: le corps de la requête n'est pas du JSON valide.
- `GeoJSON geometry required`: le champ `geometry` est absent.
- `Invalid GeoJSON geometry`: le champ `geometry` n'est pas un objet GeoJSON valide (doit contenir un champ `type`).

- 401 Non authentifié / identifiants invalides

- 404 Aucune rue trouvée à proximité (tableau vide)

- 500 Erreur interne lors de la recherche

```json
{
  "error": "Nearby streets query failed"
}
```
### Vérifier une localisation avant de créer un arrêté

- Méthode: POST
- URL: `/api/locations/check`
- Authentification requise: oui (en-têtes `X-Client-Id`, `X-Client-Secret`)
- Corps: JSON
- Réponses: 200, 400, 401, 422

Ce endpoint calcule et contrôle la géométrie d'une localisation exactement comme lors de la création d'un arrêté (`POST /api/regulations`), **sans rien enregistrer**. Il permet de connaître à l'avance les localisations qui seraient refusées, notamment celles situées hors du territoire de votre organisation (les limites géographiques des collectivités n'étant pas reproduites exactement).

#### Schéma du corps JSON

Une localisation, au même format qu'un élément de `measures[].locations` de `POST /api/regulations` (`roadType` + `namedStreet`, `departmentalRoad`, `nationalRoad`, `rawGeoJSON`, `zone` ou `wholeCity`).

#### Exemple de requête

```bash
curl -X POST \
  'https://dialog.beta.gouv.fr/api/locations/check' \
  -H 'Content-Type: application/json' \
  -H 'X-Client-Id: VOTRE_CLIENT_ID' \
  -H 'X-Client-Secret: VOTRE_CLIENT_SECRET' \
  -d '{
    "roadType": "lane",
    "namedStreet": {
      "cityCode": "60482",
      "cityLabel": "Orry-La-Ville",
      "roadName": "Rue de Sylvie",
      "direction": "BOTH"
    }
  }'
```

#### Réponses

- 200 Localisation acceptée (`geometry` contient la géométrie GeoJSON calculée)

```json
{
  "accepted": true,
  "geometry": {"type": "MultiLineString", "coordinates": [[[2.335, 48.913], [2.336, 48.914]]]}
}
```

- 400 Localisation refusée (elle le serait aussi à la création de l'arrêté)

```json
{
  "status": 400,
  "accepted": false,
  "reason": "organization_cannot_intervene_on_geometry",
  "detail": "L'organisation \"Ma collectivité\" ne semble pas avoir les compétences pour intervenir sur ce linéaire de route. S'il s'agit d'une erreur, vous pouvez contacter le support DiaLog."
}
```

Valeurs possibles de `reason` :
- `organization_cannot_intervene_on_geometry` : la localisation est hors du territoire de l'organisation. Une localisation située à moins de 100 m de la limite du territoire est acceptée.
- `geocoding_failed` : l'adresse n'est pas reconnue.
- `lane_geocoding_failed` : la voie n'a pas pu être géolocalisée entre les points indiqués.
- `intersection_not_found` : les deux rues indiquées ne se croisent pas.
- `numbered_road_geocoding_failed` : la route n'a pas pu être géolocalisée entre les PR indiqués.
- `abscissa_out_of_range` : l'abscisse n'est pas située sur la route (elle dépasse l'extrémité de la section de PR).
- `zone_without_streets` : la zone dessinée (ou une zone en exception) ne contient aucune rue.

- 401 Non authentifié / identifiants invalides

- 422 Localisation incomplète ou mal formée (même format d'erreur que `POST /api/regulations`)

## Support

Pour obtenir des identifiants d’accès ou signaler un problème, contactez l’équipe DiaLog.

### Export DATEX II

- Méthode: GET
- URL: `/api/regulations/datex.xml`
- Authentification requise: non
- Réponse: XML (`Content-Type: text/xml; charset=UTF-8`)

> ⚠️ **Déprécié.** L'ancienne URL `/api/regulations.xml` reste fonctionnelle mais est **dépréciée** : elle redirige (301) vers `/api/regulations/datex.xml` en conservant les paramètres de requête, et renvoie l'en-tête `Deprecation: true`.
>
> ⚠️ **Déprécié.** De même, l'ancienne URL de recherche JSON `/api/regulations/search` reste fonctionnelle mais est **dépréciée** : elle redirige (301) vers `/api/regulations/json` en conservant les paramètres de requête, et renvoie l'en-tête `Deprecation: true`.

#### Paramètres de requête (filtres)

- `includePermanent` (boolean, défaut `true`): inclut les arrêtés permanents.
- `includeTemporary` (boolean, défaut `true`): inclut les arrêtés temporaires.
- `includeExpired` (boolean, défaut `false`): inclut les arrêtés temporaires expirés.

Règles d’interprétation:
- Si `includePermanent=false`, les permanents sont exclus.
- Si `includeTemporary=false`, les temporaires sont exclus.
- Si les deux sont `false`, la réponse est vide.
- Lorsque `includeExpired=false`, seuls les temporaires dont la date de fin n’est pas dépassée sont renvoyés (les permanents restent inclus selon `includePermanent`).

#### Exemple de requête

```bash
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/datex.xml' -H 'Accept: application/xml'
```

Exemples avec filtres:

```bash
# Uniquement permanents
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/datex.xml?includeTemporary=false' -H 'Accept: application/xml'

# Uniquement temporaires non expirés
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/datex.xml?includePermanent=false&includeTemporary=true&includeExpired=false' -H 'Accept: application/xml'

# Tous les temporaires, y compris expirés (et sans permanents)
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/datex.xml?includePermanent=false&includeTemporary=true&includeExpired=true' -H 'Accept: application/xml'
```

#### Détails

- Le flux suit le standard DATEX II (schémas disponibles dans `docs/spec/datex2/`).
- Le document XML contient l’ensemble des arrêtés publiés, prêts à être réutilisés.

- Une période « sauf jours fériés » est exprimée par une `com:exceptionPeriod` contenant un `com:recurringSpecialDay` de type `publicHoliday`.

#### Véhicules concernés et dérogations

Chaque `trafficRegulation` porte une `condition` de type `ConditionSet` dont les sous-ensembles sont reliés par un `and` : périodes, localisations, puis le cas échéant véhicules concernés et dérogations.

- **Véhicules concernés** : un `ConditionSet` d'opérateur `or`, dont chaque condition a `negate=false`. La restriction s'applique dès que le véhicule correspond à l'une des conditions. L'ensemble est absent si la restriction vise tous les véhicules.
- **Dérogations** : un `ConditionSet` d'opérateur `and`, dont chaque condition a `negate=true`. La restriction ne s'applique donc pas dès que le véhicule ou l'usager correspond à l'une des dérogations.

Exemple pour « interdit aux poids lourds, sauf transports en commun et taxis » :

```xml
<conditions xsi:type="ConditionSet">
    <operator>or</operator>
    <conditions xsi:type="VehicleCondition">
        <negate>false</negate>
        <vehicleCharacteristics>
            <com:vehicleType>heavyGoodsVehicle</com:vehicleType>
        </vehicleCharacteristics>
    </conditions>
</conditions>
<conditions xsi:type="ConditionSet">
    <operator>and</operator>
    <conditions xsi:type="VehicleCondition">
        <negate>true</negate>
        <vehicleCharacteristics>
            <com:vehicleType>bus</com:vehicleType>
        </vehicleCharacteristics>
    </conditions>
    <conditions xsi:type="VehicleCondition">
        <negate>true</negate>
        <vehicleCharacteristics>
            <com:vehicleUsage>taxi</com:vehicleUsage>
        </vehicleCharacteristics>
    </conditions>
</conditions>
```

Correspondance entre les dérogations DiaLog et DATEX II :

| Dérogation DiaLog | Condition DATEX II |
|---|---|
| Transports en commun (`commercial`) | `VehicleCondition` — `vehicleType` = `bus` |
| Vélos (`bicycle`) | `VehicleCondition` — `vehicleType` = `bicycle` |
| Véhicules d'urgence (`emergencyServices`) | `VehicleCondition` — `vehicleUsage` = `emergencyServices` |
| Véhicules de police (`police`) | `VehicleCondition` — `vehicleUsage` = `emergencyServices` (pas de valeur DATEX II dédiée ; une seule condition si les véhicules d'urgence sont aussi exemptés) |
| Taxis / VTC (`taxi`) | `VehicleCondition` — `vehicleUsage` = `taxi` (pas de valeur DATEX II dédiée aux VTC) |
| Covoiturage (`carSharing`) | `VehicleCondition` — `vehicleUsage` = `carSharing` |
| Véhicules de livraisons (`cityLogistics`) | `VehicleCondition` — `vehicleUsage` = `cityLogistics` |
| Véhicules de l'entreprise de travaux (`roadMaintenanceOrConstruction`) | `VehicleCondition` — `vehicleUsage` = `roadMaintenanceOrConstruction` |
| Piétons (`pedestrians`) | `NonVehicularRoadUserCondition` — `nonVehicularRoadUser` = `pedestrians` |
| Desserte locale (`desserteLocale`) | `AccessCondition` — `accessConditionType` = `destinationTraffic` |
| Riverains (`localResident`) | `DriverCondition` — `driverCharacteristicsType` = `localResident` |
| Autres (`other`) | `VehicleCondition` — texte libre dans l'extension `dx:otherVehicleType` |

### Export CSV des restrictions

- Méthode: GET
- URL: `/api/regulations/csv`
- Authentification requise: non
- Réponse: CSV (`Content-Type: text/csv; charset=UTF-8`)

#### Description

Exporte la base nationale des restrictions au format CSV. **Une ligne du fichier correspond à une emprise** (localisation d'une mesure) : un arrêté comportant plusieurs mesures, chacune sur plusieurs emprises, génère donc plusieurs lignes.

Le fichier est encodé en UTF-8 (avec BOM) et délimité par des points-virgules (`;`), pour un usage direct dans Excel.

Sans aucun filtre, l'export porte sur **toute la base publiée** (tous statuts confondus). Cet export complet est pré-généré chaque nuit et servi depuis un cache, afin de garantir un téléchargement rapide.

#### Colonnes

| Colonne | Description |
| --- | --- |
| `arrete_uuid` | UUID de l'arrêté. |
| `arrete_titre` | Titre de l'arrêté. |
| `arrete_categorie` | Nature de l'arrêté (`permanentRegulation` ou `temporaryRegulation`). |
| `arrete_statut` | Statut de l'arrêté. |
| `date_debut` | Date de début de vigueur (`AAAA-MM-JJ`). |
| `date_fin` | Date de fin de vigueur (vide pour un arrêté permanent). |
| `organisation` | Organisation émettrice. |
| `lien_pdf` | Lien vers le document source (PDF) le cas échéant. |
| `mesure_uuid` | UUID de la mesure. |
| `type_restriction` | Type de restriction (`alternateRoad`, `noOvertaking`, `noEntry`, `speedLimitation`, `parkingProhibited`, `oneWay`). |
| `types_vehicules` | Types de véhicules concernés par la restriction (vide si tous les véhicules). |
| `exceptions` | Types de véhicules exemptés de la restriction. |
| `sauf_jours_feries` | `oui` si au moins une période de la mesure exclut les jours fériés, `non` sinon. |
| `jours_feries_exclus` | Jours fériés exclus (`AAAA-MM-JJ`, séparés par des virgules), parmi les jours d'application des périodes de la mesure. Pour une période sans date de fin, limités aux 12 prochains mois. |
| `emprise_uuid` | UUID de l'emprise. |
| `emprise_type` | Type d'emprise (voie nommée, route numérotée, ville entière, zone…). |
| `emprise_libelle` | Libellé lisible de l'emprise. |

#### Paramètres de requête (filtres)

Les mêmes filtres que l'API JSON de recherche (`GET /api/regulations/json`) sont disponibles. Dès qu'un filtre est fourni, l'export est calculé à la volée.

- `status` (`current` | `expired` | `upcoming` | `all`, défaut `all`): statut de vigueur.
- `inseeCode` (string): code INSEE exact d'une commune.
- `collectivityType` (`commune` | `departement` | `epci` | `region`) et `collectivityCode` (string): collectivité du [COG](https://www.insee.fr/fr/information/2560452) (code INSEE de la commune, code du département, SIREN de l'EPCI ou code de la région). Ne retient que les arrêtés dont au moins une emprise intersecte le contour de la collectivité. Les deux paramètres sont requis ensemble ; une collectivité invalide ou inconnue renvoie une erreur 400.
- `dateStart` / `dateEnd` (date ISO 8601): plage de dates de vigueur.
- `category` (`permanentRegulation` | `temporaryRegulation`): nature de l'arrêté.
- `measureType` (string): type de restriction.
- `includeHeavyGoodsVehicle` (boolean, défaut `true`): inclut les restrictions poids lourds.

#### Exemple de requête

```bash
# Export complet (toute la base)
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/csv' -o restrictions.csv

# Uniquement les arrêtés en vigueur d'une commune
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/csv?status=current&inseeCode=75056' -o restrictions.csv

# Uniquement les arrêtés en vigueur d'un département
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/csv?status=current&collectivityType=departement&collectivityCode=93' -o restrictions.csv
```

### Export CIFS (Waze)

- Méthode: GET
- URL: `/api/regulations/cifs.xml`
- Authentification requise: non
- Réponse: XML (`Content-Type: text/xml; charset=UTF-8`)

#### Exemple de requête

```bash
curl -X GET 'https://dialog.beta.gouv.fr/api/regulations/cifs.xml' -H 'Accept: application/xml'
```

#### Source des incidents

Chaque incident identifie l'organisation émettrice de l'arrêté dans l'élément `<source>` :

- `reference` : code de l'organisation (code INSEE pour une commune), ou `dialog.beta.gouv.fr` si l'organisation n'a pas de code.
- `name` : nom de l'organisation suivi de `(DiaLog)`, par exemple `Métropole Européenne de Lille (DiaLog)`.
- `url` : URL de l'arrêté sur DiaLog.

#### Limitations

- Le format CIFS ne permettant pas d'exprimer d'exceptions, une période « sauf jours fériés » est découpée en plusieurs incidents excluant chacun des jours fériés à venir. Le premier incident conserve l'identifiant habituel, les suivants sont suffixés par leur date de début (`:AAAAMMJJ`).
- En raison des limites du format propriétaire CIFS (Waze), seules les interdictions de circulation temporaires s'appliquant à tous les véhicules sont exposées. Les autres cas (ex. zone 30, restrictions poids lourds, permanentes, etc.) ne sont pas inclus.
- Une `<polyline>` CIFS décrit un seul tracé continu. Une emprise composée de plusieurs tronçons disjoints est donc exposée sous la forme d'un incident par tronçon, dont l'`id` est suffixé par le rang du tronçon (`:1`, `:2`, ...).
- Pour un incident à sens unique (`ONE_DIRECTION`), l'ordre des points de la `<polyline>` donne le sens fermé : aucun tronçon n'y est parcouru à rebours. Les tronçons qui ne s'enchaînent pas dans ce sens (chaussées séparées, branche d'un carrefour) sont eux aussi exposés chacun dans son incident, avec le même suffixe.

### Géométries des organisations (statistiques)

- Méthode: GET
- URL: `/api/stats`
- Authentification requise: non
- Réponse: JSON (`Content-Type: application/json`)

#### Description

Cet endpoint retourne les géométries de l'ensemble des organisations enregistrées dans DiaLog au format GeoJSON. Il est principalement utilisé pour afficher la couverture géographique des organisations sur une carte (page statistiques).

#### Format de réponse

Le format respecte la spécification GeoJSON (RFC 7946). Les géométries peuvent être de différents types selon les organisations:
- `Polygon`: pour les organisations couvrant une zone géographique (commune, département, etc.)
- `MultiPolygon`: pour les organisations avec plusieurs zones non contiguës

#### Exemple de requête

```bash
curl -X GET 'https://dialog.beta.gouv.fr/api/stats' -H 'Accept: application/json'
```

#### Exemple de réponse

```json
{
  "type": "FeatureCollection",
  "features": [
    {
      "type": "Feature",
      "geometry": {
        "type": "Polygon",
        "coordinates": [
          [
            [2.224122, 48.841620],
            [2.469920, 48.815573],
            [2.469920, 48.902158],
            [2.224122, 48.902158],
            [2.224122, 48.841620]
          ]
        ]
      },
      "properties": {
        "uuid": "123e4567-e89b-12d3-a456-426614174000",
        "name": "Ville de Paris",
        "code": "75056",
        "codeType": "insee",
        "departmentName": "Paris",
        "departmentCode": "75"
      }
    },
    {
      "type": "Feature",
      "geometry": {
        "type": "Polygon",
        "coordinates": [
          [
            [2.373620, 48.892722],
            [2.404251, 48.892722],
            [2.404251, 48.909017],
            [2.373620, 48.909017],
            [2.373620, 48.892722]
          ]
        ]
      },
      "properties": {
        "uuid": "234e5678-e89b-12d3-a456-426614174001",
        "name": "Ville de Saint-Denis",
        "code": "93066",
        "codeType": "insee",
        "departmentName": "Seine-Saint-Denis",
        "departmentCode": "93"
      }
    }
  ]
}
```

#### Propriétés des features

Chaque feature contient les propriétés suivantes:

- `uuid` (string): Identifiant unique de l'organisation
- `name` (string): Nom de l'organisation
- `code` (string, nullable): Code de l'organisation (ex. code INSEE)
- `codeType` (string, nullable): Type de code (`insee`, `siren`, etc.)
- `departmentName` (string, nullable): Nom du département
- `departmentCode` (string, nullable): Code du département

#### Notes

- Seules les organisations possédant une géométrie valide et non vide sont incluses dans la réponse.
- Les coordonnées utilisent le système de référence WGS84 (EPSG:4326).
- Cet endpoint est public et ne nécessite pas d'authentification pour faciliter l'affichage des statistiques.
