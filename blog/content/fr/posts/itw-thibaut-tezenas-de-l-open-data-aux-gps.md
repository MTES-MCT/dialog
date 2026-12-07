---
title: De l'open data aux GPS - Interview de Thibaut Tezenas.
description: Beaucoup de collectivités publient déjà, sans toujours le savoir, des données utiles aux GPS :\ zones 30, limitations de vitesse, interdictions aux poids lourds… Encore faut-il les trouver, les comprendre et les traduire en arrêtés lisibles par une machine. C'est le travail de Thibaut Tezenas,* data engineer *dans l'équipe DiaLog depuis 2026. Présentation.

date: "2026-12-01"
callout:
    title: Devenez utilisateur DiaLog
    description: "Vous travaillez pour une collectivité et souhaitez expérimenter DiaLog ? Vous souhaitez pouvoir utiliser les données DiaLog pour vos besoins opérationnels ou dans un service numérique tiers ? Envoyez-nous un mail et nous vous recontacterons au plus vite."
    link:
        title: Contacter l'équipe
        url: mailto:dialog@beta.gouv.fr
tags:
  - Interview
  - Géodata
---
    
:::callout
Ingénieur et docteur en robotique de formation, Thibaut Tezenas s'est tourné vers la donnée.\
Il est data engineer chez DiaLog depuis août 2026 et conçoit les programmes qui trouvent, vérifient et mettent à jour les arrêtés de circulation publiés en open data.\
Il a cofondé [Murmures](https://www.murmures.coop/nous), une coopérative grenobloise où consultant·e·s en informatique et aides à domicile touchent le même salaire.
:::

<div class="contenu-article">
1er décembre 2026 · Rédigé par Stéphane Schultz et Thibaut Tezenas.


## Thibaut, quel est ton rôle chez DiaLog ?

Je suis *data engineer* dans l'équipe depuis 2026. Ce poste n'existait pas au démarrage de la start-up. Il est devenu évident pour l'équipe depuis que nous nous intéressons aux données déjà publiées.

Pour mémoire, DiaLog numérise la réglementation routière : les arrêtés qui ferment une rue, limitent une vitesse ou interdisent un pont aux camions. Une partie de ces règles est saisie directement par les collectivités dans DiaLog. Une autre est récupérée depuis les éditeurs comme Litteralis ou Kadri. Mais beaucoup de données existent déjà ailleurs, publiées en open data sur les portails des villes, des métropoles ou des départements.

Mon travail est d'aller chercher ces données et de les transformer pour les faire rentrer dans le modèle de DiaLog. Je construis pour cela des automatisations et des intégrations à partir de données. Ainsi, la collectivité n'a pas à ressaisir ce qu'elle a déjà publié. 

## Il y a des milliers de jeux de données dans des centaines de plateformes locales d'open data. Comment t'y retrouves-tu ?

On a dressé une liste de 225 collectivités prioritaires : les départements, les métropoles et les intercommunalités de plus de 100 000 habitants. Depuis fin septembre, un programme en étudie une par jour, à la recherche de données qui "ressemblent à" de la réglementation de circulation. Une fois par mois, il refait aussi un tour plus large.

Prenons l'exemple des zones 30 de Toulouse. Le jeu de données décrit près de 18 000 portions de rues, chacune avec le numéro de l'arrêté qui la concerne. Il est mis à jour chaque jour. Nous contacterons prochainement la collectivité pour lui proposer de diffuser ses données sur DiaLog.

En deux mois nous avons repéré 65 jeux de données de ce type sur 17 portails différents. Le champ des restrictions qui intéressent DiaLog est large : on y trouve des limitations de vitesse dans l'Ain, des barrières de dégel en Haute-Marne, ou encore les arrêtés de travaux d'Orléans Métropole.

{% image "./img/1-721c80cb-ffed-47de-9d2d-eded7b278c11.png", "Huit étapes de la découverte d'une couche à son intégration", [450, 800], "(max-width: 800px) 80vw, 800px" %}

## Une fois le jeu de données sélectionné, que se passe-t-il ?

Il faut l'explorer : que contient-il vraiment, est-il fiable, est-il à jour ? Cette première analyse est confiée à une intelligence artificielle, qui travaille en autonomie et rédige un rapport. Elle explore un nouveau jeu de données chaque jour, et en a déjà passé 43 en revue. Ensuite nous prenons contact avec chaque collectivité pour améliorer et valider les données avant publication sur DiaLog.

L'IA pour nous n'est qu'un outil : la valeur de mon travail est dans l'accompagnement que je propose aux collectivités : l'analyse de leurs données, les échanges et les conseils pour faire évoluer en qualité et robustesse leur production.

Toutes les données ne passent pas l'analyse : par exemple ici 17 ont été écartées et 25 attendent des réponses de la collectivité qui les a publiées. 

{% image "./img/2-3932b842-f923-4a92-b00b-c607fdb01749.png", "Quelques exemples de couches repérées", [450, 800], "(max-width: 800px) 80vw, 800px" %}

## Comment transforme-t-on un fichier en restrictions utilisables par un GPS ?

Chaque collectivité publie à sa façon : noms de colonnes, formats de dates, manière de décrire les véhicules… Il faut donc "traduire" ces données dans un langage compréhensible par les machines des réutilisateurs. Pour que cette traduction soit toujours faite de la même manière, on a défini des règles, environ 70. Par exemple : un arrêté temporaire doit avoir une date de début et une date de fin. Et nous appliquons notre règle d'or : au moindre doute, on ne prend pas en compte la donnée pour éviter qu'elle soit reprise par erreur par les gps. Si une donnée nous semble fausse, on ne la corrige pas nous-mêmes, on la signale à la collectivité.

Ces règles sont rangées dans une boîte à outils commune. On l'écrit une fois, et elle sert à toutes les collectivités. Pour les tonnages de Limoges, par exemple, on a transformé 390 lignes de données en 62 arrêtés publiés avec très peu de développements dédiés.

{% image "./img/3-c8683cb2-7c82-450e-8e12-9ef751948d26.png", "69 règles, rangées en neuf familles", [450, 800], "(max-width: 800px) 80vw, 800px" %}

## Et une fois les données publiées dans DiaLog, comment s'assurer de leur mise à jour ?

Avant la mise en ligne, on prévient la collectivité, ou on lui demande son accord. Un jeu de données ne sera publié que si la collectivité s'engage à le tenir à jour. Ensuite, chaque nuit, un programme relit le jeu de données publié par la collectivité. Il ne met à jour dans DiaLog que ce qui a changé : les arrêtés nouveaux, modifiés ou supprimés.

Si une source pose problème, par exemple si son volume s'effondre du jour au lendemain, elle est mise en pause, et les autres continuent de tourner. Chaque matin, je reçois un message qui résume ce qui a été mis à jour et ce qui est en pause. Si Toulouse modifie une zone 30 aujourd'hui, l'information arrive dans DiaLog dès demain, et donc dans les GPS qui utilisent nos données.

## Où en es-tu aujourd'hui, et quelle est la suite ?

Aujourd'hui, treize couches de données issues de l'open data sont intégrées à DiaLog et se mettent à jour automatiquement. 

Pour aller plus vite, nous lançons une expérimentation qui permettra d'intégrer automatiquement, à grande échelle, les couches repérées par la prospection, et les afficher sur un site de démonstration. Notre objectif est d'en présenter une cinquantaine début janvier. Ce ne sont pas des intégrations définitives, et rien ne part dans la base nationale sans l'accord de la collectivité rappelons-le. 

Notre but c’est de pouvoir initier un premier échange se fait sur du concret : voici votre couche, voici ce qu'elle donne dans DiaLog, et voici ce qu’on pourrait améliorer ensemble.

Vous publiez une couche de ce type en open data ? Écrivez-nous à dialog@beta.gouv.fr.



Pour mémoire, voici les circuits actuels de provenance des données recueillies dans la base de données DiaLog :

{% image "./img/4-5123d0a5-7684-4151-9caf-a82717cccfd6.png", "Circuit des données de restriction dans DiaLog", [800, 800], "(max-width: 800px) 80vw, 800px" %}


***

**DiaLog** est une start-up d'État qui numérise la réglementation routière pour la rendre disponible dans les GPS et les services de mobilité. Votre collectivité publie des données de circulation, ou souhaite le faire ? Prenez rendez-vous avec l'équipe ou écrivez-nous.
</div>
