<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Admin;

use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class DashboardControllerTest extends AbstractWebTestCase
{
    public function testDashboard(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/admin');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertSame('DiaLog', $crawler->filter('span.logo-custom')->text());
        // Le style du tableau de bord ne s'applique qu'à cette page
        $this->assertCount(1, $crawler->filter('link[rel="stylesheet"][href*="/build/admin"]'));
        $this->assertStringContainsString('app-admin-dashboard', $crawler->filter('body')->attr('class'));
        $this->assertSame('Tableau de bord', $crawler->filter('h1')->text());
        $this->assertSame('Données au 09/06/2023, hors organisation DiaLog.', $crawler->filter('.app-stats__date')->text());

        // La CSP des pages EasyAdmin porte un nonce : un attribut style serait bloqué par le navigateur
        $this->assertCount(0, $crawler->filter('.app-stats [style]'));
        $this->assertSame(
            ['100%', '0%', '40%', '60%'],
            $crawler->filter('.app-stats-bars__bar')->slice(0, 4)->each(fn ($node) => $node->attr('width')),
        );

        // Chiffres clés : arrêtés publiés, en vigueur, organisations actives, utilisateurs actifs
        $this->assertSame(['4', '1', '1', '3'], $crawler->filter('.app-stats-tile__value')->each(fn ($node) => $node->text()));
        $this->assertSame(
            ['+0 sur la période (saisie DiaLog)', '25 % des arrêtés publiés', 'sur 3 organisations inscrites', 'sur 4 comptes'],
            $crawler->filter('.app-stats-tile__detail')->each(fn ($node) => $node->text()),
        );

        // Filtre par période : par défaut les douze derniers mois, mois en cours compris
        $this->assertSame('2022-07-01', $crawler->filter('input[name="from"]')->attr('value'));
        $this->assertSame('2023-06-09', $crawler->filter('input[name="to"]')->attr('value'));
        $this->assertSame('2023-06-09', $crawler->filter('input[name="to"]')->attr('max'));
        $this->assertSame(
            [
                '30 jours' => '/admin?from=2023-05-10&to=2023-06-09',
                '90 jours' => '/admin?from=2023-03-11&to=2023-06-09',
                '12 mois' => '/admin?from=2022-07-01&to=2023-06-09',
                '2023' => '/admin?from=2023-01-01&to=2023-06-09',
                '2022' => '/admin?from=2022-01-01&to=2022-12-31',
            ],
            array_combine(
                $crawler->filter('.app-stats-filter__preset')->each(fn ($node) => $node->text()),
                $crawler->filter('.app-stats-filter__preset')->each(fn ($node) => $node->attr('href')),
            ),
        );
        $this->assertSame('12 mois', $crawler->filter('.app-stats-filter__preset[aria-current="true"]')->text());
        $this->assertSame('Évolution du 01/07/2022 au 09/06/2023', $crawler->filter('.app-stats__title')->first()->text());

        // Même définition d'un utilisateur actif que sur la page de statistiques, rappelée en info-bulle
        $this->assertSame(
            'Comptes ayant créé au moins un arrêté dans les 30 derniers jours, hors arrêtés intégrés automatiquement (API, imports)',
            $crawler->filter('.app-stats-tile__label')->eq(3)->attr('title'),
        );

        // Un titre par carte
        $this->assertSame(
            [
                'Publications par mois',
                'Organisations inscrites',
                'Utilisateurs inscrits',
                'Appels à l\'API par mois',
                'Temporaires et permanents',
                'Statut de publication',
                'Par objet',
                'Par type de restriction',
                'Par type d\'emprise',
                'Par source',
                'Véhicules concernés',
                'Poids lourds : tonnage maximal (PTAC)',
                'Organisations les plus actives',
                'Activation des organisations',
                'Par type de collectivité',
                'Utilisateurs actifs',
                'Appels à l\'API',
            ],
            $crawler->filter('.app-stats-card__title')->each(fn ($node) => $node->text()),
        );

        // Quatre histogrammes sur douze mois, de juillet 2022 à juin 2023 (mois en cours, donc incomplet).
        // L'année est rappelée sous le premier mois et sous janvier.
        $charts = $crawler->filter('.app-stats-chart');
        $this->assertCount(4, $charts);
        $this->assertSame(
            ['juil. 2022', 'août', 'sept.', 'oct.', 'nov.', 'déc.', 'janv. 2023', 'févr.', 'mars', 'avr.', 'mai', 'juin*'],
            $charts->eq(0)->filter('.app-stats-chart__month')->each(fn ($node) => $node->text()),
        );

        // Publications par mois : aucun arrêté saisi dans DiaLog n'a été publié sur la période
        $this->assertSame(['Temporaires', 'Permanents'], $crawler->filter('.app-stats-legend')->eq(0)->filter('li')->each(fn ($node) => $node->text()));
        $this->assertSame(array_fill(0, 12, '0'), $charts->eq(0)->filter('.app-stats-chart__total')->each(fn ($node) => $node->text()));
        $this->assertSame('Temporaires : 0, Permanents : 0', $charts->eq(0)->filter('.app-stats-chart__column')->first()->attr('title'));

        // Organisations inscrites : cumul en fin de mois, hauteur proportionnelle au maximum (160 px).
        // La troisième organisation des fixtures s'inscrit le 24 juin 2023, après la date du jour des tests.
        $this->assertSame(
            ['0', '0', '0', '0', '1', '1', '1', '2', '2', '2', '2', '2'],
            $charts->eq(1)->filter('.app-stats-chart__total')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            ['80', '80', '80', '160', '160', '160', '160', '160'],
            $charts->eq(1)->filter('svg')->each(fn ($node) => $node->attr('height')),
        );
        // Chiffres de la période, rappelés sous le titre de chaque histogramme
        $this->assertSame(
            [
                'Saisis dans DiaLog et publiés sur la période : 0. Les arrêtés importés, recréés à chaque import, ne sont pas datés.',
                '+2 sur la période. Cumul en fin de mois.',
                '+0 sur la période. Cumul en fin de mois.',
                'Appels réussis sur la période : 0',
            ],
            $crawler->filter('.app-stats__grid--wide .app-stats-card__subtitle')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            ['app-stats-chart__bar app-stats-color-1'],
            array_values(array_unique($charts->eq(1)->filter('svg')->each(fn ($node) => $node->attr('class')))),
        );

        // Répartitions : libellés traduits, nombres et parts
        $this->assertSame(
            [
                'Temporaires 4 · 100 %',
                'Permanents 0 · 0 %',
                'Publiés 4 · 40 %',
                'Brouillons 6 · 60 %',
                'Travaux 4 · 100 %',
                'Circulation interdite 4 · 100 %',
                'Voie (rue, avenue, boulevard) 5 · 63 %',
                'Route départementale 2 · 25 %',
                'Tracé de linéaire (voie) 1 · 13 %',
                'Saisie dans DiaLog 3 · 75 %',
                'Import Litteralis 1 · 25 %',
                'Tous les véhicules 3 · 75 %',
                'Crit\'Air 1 · 25 %',
                'Gabarit 1 · 25 %',
                'Matières dangereuses 1 · 25 %',
                'Poids lourds 1 · 25 %',
                '3,5 t 1 · 100 %',
                'Inscrites 3 · 100 %',
                'Au moins un arrêté créé 2 · 67 %',
                'Au moins un arrêté publié 2 · 67 %',
                'Publication dans les 90 jours 1 · 33 %',
                'Départements 1 · 33 %',
                'Communes 1 · 33 %',
                'Régions 1 · 33 %',
            ],
            $crawler->filter('.app-stats-bars__row')->each(fn ($node) => $node->text()),
        );

        // Organisations les plus actives
        $this->assertSame(
            [
                'Département de Seine-Saint-Denis Département 3 3 0 05/09/2024',
                'Région Ile de France Région 1 1 0 02/11/2021',
            ],
            $crawler->filter('.app-stats-table tbody tr')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            'Arrêtés saisis dans DiaLog et publiés du 01/07/2022 au 09/06/2023',
            $crawler->filter('.app-stats-table th')->eq(4)->attr('title'),
        );

        // Utilisateurs actifs sur 7, 30 et 90 jours
        $this->assertSame(['3', '3', '3'], $crawler->filter('.app-stats-figures__value')->each(fn ($node) => $node->text()));

        // Aucun appel d'API dans les fixtures
        $this->assertSame('Aucune donnée pour le moment.', $crawler->filter('.app-stats__empty')->text());
    }

    public function testDashboardFilteredByPeriod(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        // Du 2 novembre 2021 au 13 février 2023 : deux arrêtés saisis dans DiaLog et publiés
        // (un par organisation), deux organisations inscrites, aucun utilisateur
        $crawler = $client->request('GET', '/admin?from=2021-11-02&to=2023-02-13');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('2021-11-02', $crawler->filter('input[name="from"]')->attr('value'));
        $this->assertSame('2023-02-13', $crawler->filter('input[name="to"]')->attr('value'));
        // Aucun raccourci ne correspond à cette période
        $this->assertCount(0, $crawler->filter('.app-stats-filter__preset[aria-current="true"]'));
        $this->assertSame('Évolution du 02/11/2021 au 13/02/2023', $crawler->filter('.app-stats__title')->first()->text());

        // Les chiffres « à ce jour » ne bougent pas, celui de la période suit le filtre
        $this->assertSame(['4', '1', '1', '3'], $crawler->filter('.app-stats-tile__value')->each(fn ($node) => $node->text()));
        $this->assertSame('+2 sur la période (saisie DiaLog)', $crawler->filter('.app-stats-tile__detail')->first()->text());
        // Le mini-histogramme de la tuile se limite aux douze derniers mois de la période
        $this->assertCount(12, $crawler->filter('.app-stats-spark__bar'));

        // Seize mois, de novembre 2021 à février 2023 ; le premier et le dernier ne sont pas entiers
        $charts = $crawler->filter('.app-stats-chart');
        $this->assertSame(
            ['nov.* 2021', 'déc.', 'janv. 2022', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.', 'janv. 2023', 'févr.*'],
            $charts->eq(0)->filter('.app-stats-chart__month')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            ['1', '0', '1', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0'],
            $charts->eq(0)->filter('.app-stats-chart__total')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            ['0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '1', '1', '1', '2'],
            $charts->eq(1)->filter('.app-stats-chart__total')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            [
                'Saisis dans DiaLog et publiés sur la période : 2. Les arrêtés importés, recréés à chaque import, ne sont pas datés.',
                '+2 sur la période. Cumul en fin de mois.',
                '+0 sur la période. Cumul en fin de mois.',
                'Appels réussis sur la période : 0',
            ],
            $crawler->filter('.app-stats__grid--wide .app-stats-card__subtitle')->each(fn ($node) => $node->text()),
        );

        // Le classement des organisations reste celui du total publié
        $this->assertSame(
            [
                'Département de Seine-Saint-Denis Département 3 3 +1 05/09/2024',
                'Région Ile de France Région 1 1 +1 02/11/2021',
            ],
            $crawler->filter('.app-stats-table tbody tr')->each(fn ($node) => $node->text()),
        );

        // Les répartitions décrivent l'ensemble des arrêtés publiés, quelle que soit la période
        $this->assertSame('Temporaires 4 · 100 %', $crawler->filter('.app-stats-bars__row')->first()->text());
    }

    public function testDashboardWithInvalidPeriod(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);

        // Dates inexistantes ou illisibles : la période par défaut s'applique
        $crawler = $client->request('GET', '/admin?from=2023-02-31&to=demain');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('2022-07-01', $crawler->filter('input[name="from"]')->attr('value'));
        $this->assertSame('2023-06-09', $crawler->filter('input[name="to"]')->attr('value'));

        // Bornes inversées et fin dans le futur : remises dans l'ordre, sans dépasser la date du jour
        $crawler = $client->request('GET', '/admin?from=2024-01-01&to=2023-05-20');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('2023-05-20', $crawler->filter('input[name="from"]')->attr('value'));
        $this->assertSame('2023-06-09', $crawler->filter('input[name="to"]')->attr('value'));
    }

    public function testLongBreakdownIsFolded(): void
    {
        // Avec les données réelles, le classement des tonnages compte une trentaine de valeurs :
        // au-delà de la limite, les lignes sont repliées dans un bloc à déplier.
        static::createClient();
        $twig = static::getContainer()->get('twig');
        $html = $twig
            ->createTemplate("{% import 'admin/index.html.twig' as stats %}{{ stats.breakdown(rows, null, {'unknown': 'Tonnage non précisé'}, null, 't', 2) }}")
            ->render(['rows' => ['3.5' => 2285, '7.5' => 232, 19 => 140, 'unknown' => 7, 44 => 1]]);
        $crawler = new Crawler('<div id="root">' . $html . '</div>');

        // Deux lignes affichées d'emblée
        $this->assertSame(
            ['3,5 t 2 285 · 86 %', '7,5 t 232 · 8,7 %'],
            $crawler->filter('#root > .app-stats-bars > .app-stats-bars__row')->each(fn ($node) => $node->text()),
        );
        // Les trois suivantes repliées, avec leur total ; une part infime ne s'affiche pas « 0,0 % »
        $this->assertSame('3 autres valeurs, 148 au total', $crawler->filter('#root > details > summary')->text());
        $this->assertSame(
            ['19 t 140 · 5,3 %', 'Tonnage non précisé 7 · 0,3 %', '44 t 1 · < 0,1 %'],
            $crawler->filter('#root > details .app-stats-bars__row')->each(fn ($node) => $node->text()),
        );

        // Sous la limite, rien n'est replié
        $html = $twig
            ->createTemplate("{% import 'admin/index.html.twig' as stats %}{{ stats.breakdown(rows, null, {}, null, 't', 2) }}")
            ->render(['rows' => ['3.5' => 4, 19 => 1]]);
        $crawler = new Crawler('<div id="root">' . $html . '</div>');
        $this->assertCount(0, $crawler->filter('details'));
        $this->assertCount(2, $crawler->filter('.app-stats-bars__row'));
    }

    public function testDashboardWithoutAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin');

        $this->assertResponseRedirects('http://localhost/login', 302);
    }

    public function testDashboardWithRoleUser(): void
    {
        $client = $this->login();
        $client->request('GET', '/admin');

        $this->assertResponseStatusCodeSame(403);
    }
}
