# Données

## Liste des communes

DiaLog utilise la liste des communes publiée au format JSON par [etalab/decoupage-administratif](https://github.com/etalab/decoupage-administratif).

Le fichier JSON est traité pour produire un fichier SQL est ensuite importé dans la base de données à l'aide d'une commande Symfony personnalisée.

* Lors du dev, l'import est fait automatiquement lors de `make install`.
* En production, l'import étant suffisamment rapide (moins d'une seconde), il est fait à chaque déploiement.

Pour importer les données manuellement, utiliser :

```bash
make data_install
```

Pour mettre à jour les données sources, lancer :

```bash
make data_update
make data_install # Pour recharger dans la base de données
```

## Contours des collectivités (COG)

Le filtre par collectivité de l'API (`collectivityType` / `collectivityCode` sur `/api/regulations/json` et `/api/regulations/csv`) et de la carte (`/carte?collectivityType=departement&collectivityCode=93`) s'appuie sur les contours des communes, départements, EPCI et régions du [Code officiel géographique](https://www.insee.fr/fr/information/2560452). Un arrêté (ou, sur la carte, une localisation) est retenu si au moins une de ses localisations intersecte le contour de la collectivité.

Les contours sont ceux publiés par Etalab ([contours-administratifs](https://etalab-datasets.geo.data.gouv.fr/contours-administratifs/), dérivés d'ADMIN EXPRESS et du COG, simplifiés à 50 m). L'API Géo ne fournit pas les contours des départements et régions. Ils sont stockés dans la table `fr_collectivity` par la commande `app:data:fr_collectivities` (téléchargement d'environ 25 Mo, moins d'une minute).

* Lors du dev, l'import est fait lors de `make install` s'il n'a jamais été fait.
* En production, l'import est fait au déploiement (`scalingo-postdeploy`) avec `--if-empty` : seuls les types de collectivités absents de la table sont importés.
* En test, des contours fictifs sont chargés par `CollectivityFixture`.

Pour mettre à jour les contours (une fois par an, après la publication du nouveau COG), lancer :

```bash
make data_collectivities # en dev
php bin/console app:data:fr_collectivities # en production (scalingo run)
```

L'option `--type` permet de n'importer qu'un type de collectivité (`commune`, `departement`, `epci` ou `region`).

## Liste des gestionnaires de routes départementales

Pour le type de localisation "Route départementale", DiaLog récupère la liste dans la documentation PDF de la BD TOPO. (Il n'existe pas de table BD TOPO des gestionnaires de routes.)

On stocke un copier-coller de la liste dans un fichier `data/gestionnaires.txt` qui est ensuite traité en PHP. Cela réduit le besoin de formatage manuel.

Pour mettre à jour cette liste, ouvrir la dernière version de la [documentation](https://geoservices.ign.fr/documentation/donnees/vecteur/bdtopo) (fichier "Descriptif du contenu"), puis :

* Aller à la section "Route numérotée ou nommée > Type de route = « Départementale » > Valeurs du champ « Gestionnaire » associées" (page 300)
* Copier-coller la liste dans `data/gestionnaires.txt`
* Retirer la valeur "Sans valeur"
