<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Admin;

use App\Domain\User\Repository\OrganizationRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Fixtures\OrganizationFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;

final class OrganizationCrudControllerTest extends AbstractWebTestCase
{
    public function testIndex(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/admin?crudAction=index&crudControllerFqcn=App%5CInfrastructure%5CController%5CAdmin%5COrganizationCrudController');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertSame('Organisations', $crawler->filter('h1')->text());
    }

    public function testIndexWithoutAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin?crudAction=index&crudControllerFqcn=App%5CInfrastructure%5CController%5CAdmin%5COrganizationCrudController');

        $this->assertResponseRedirects('http://localhost/login', 302);
    }

    public function testIndexWithRoleUser(): void
    {
        $client = $this->login();
        $client->request('GET', '/admin?crudAction=index&crudControllerFqcn=App%5CInfrastructure%5CController%5CAdmin%5COrganizationCrudController');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSyncGeometryForOrganization(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/admin?crudAction=index&crudControllerFqcn=App%5CInfrastructure%5CController%5CAdmin%5COrganizationCrudController');
        $this->assertResponseIsSuccessful();

        $link = $crawler
            ->filter(\sprintf('a[href*="crudAction=syncGeometrieForOrganization"][href*="entityId=%s"]', OrganizationFixture::SAINT_OUEN_ID))
            ->first()
            ->link();
        $client->click($link);
        $crawler = $client->followRedirect();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('La synchronisation de la géométrie a été effectuée avec succès.', $crawler->filter('.alert-success')->text());
        $this->assertCount(0, $crawler->filter('.alert-danger'));
    }

    public function testSyncGeometryForOrganizationWithoutBoundaries(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/admin?crudAction=index&crudControllerFqcn=App%5CInfrastructure%5CController%5CAdmin%5COrganizationCrudController');
        $this->assertResponseIsSuccessful();

        // L'API Géo ne renvoie aucun contour pour ce code territorial
        $link = $crawler
            ->filter(\sprintf('a[href*="crudAction=syncGeometrieForOrganization"][href*="entityId=%s"]', OrganizationFixture::SEINE_SAINT_DENIS_ID))
            ->first()
            ->link();
        $client->click($link);
        $crawler = $client->followRedirect();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'Aucun contour géographique n\'a pu être récupéré pour le code territorial 93 (departement). Vérifiez le code saisi.',
            $crawler->filter('.alert-danger')->text(),
        );
        $this->assertCount(0, $crawler->filter('.alert-success'));
    }

    public function testEditDir(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);

        // Un second département, en plus de la Seine-Saint-Denis des fixtures
        static::getContainer()->get('doctrine.dbal.default_connection')->executeStatement(
            "INSERT INTO fr_collectivity (type, code, name, geometry)
            VALUES ('departement', '75', 'Paris', ST_GeomFromText('POLYGON((2.25 48.82, 2.41 48.82, 2.41 48.9, 2.25 48.9, 2.25 48.82))', 4326))",
        );

        /** @var OrganizationRepositoryInterface */
        $organizationRepository = static::getContainer()->get(OrganizationRepositoryInterface::class);
        $pointInParis = '{"type":"Point","coordinates":[2.33,48.86]}';
        $pointInSeineSaintDenis = '{"type":"Point","coordinates":[2.45,48.91]}';
        $this->assertFalse($organizationRepository->canInterveneOnGeometry(OrganizationFixture::SEINE_SAINT_DENIS_ID, $pointInParis));

        $editUrl = \sprintf(
            '/admin?crudAction=edit&crudControllerFqcn=App%%5CInfrastructure%%5CController%%5CAdmin%%5COrganizationCrudController&entityId=%s',
            OrganizationFixture::SEINE_SAINT_DENIS_ID,
        );
        $crawler = $client->request('GET', $editUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSame(
            ['Paris (75)', 'Seine-Saint-Denis (93)'],
            $crawler->filter('select[name="Organization[perimeterDepartmentCodes][]"] option')->each(static fn ($option) => $option->text()),
        );

        // Le type d'organisation pilote l'affichage : départements pour une DIR, code territorial et département pour les autres
        $this->assertCount(1, $crawler->filter('form[data-controller="value-toggle"] select[name="Organization[codeType]"][data-value-toggle-target="source"][data-action="change->value-toggle#update"]'));
        $this->assertSame(
            ['Départements du périmètre'],
            $crawler->filter('[data-value-toggle-target="section"][data-shown-for="dir"] > label')->each(static fn ($label) => $label->text()),
        );
        $this->assertSame(
            ['Code territorial', 'Code du département', 'Nom du département'],
            $crawler->filter('[data-value-toggle-target="section"][data-hidden-for="dir"] > label')->each(static fn ($label) => $label->text()),
        );

        // Une DIR sans département n'aurait pas de contour
        $form = $crawler->selectButton('Enregistrer et quitter')->form();
        $form['Organization[codeType]'] = 'dir';
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Sélectionnez au moins un département : ils forment le contour de la DIR.', $crawler->filter('.invalid-feedback')->text());

        $form = $crawler->selectButton('Enregistrer et quitter')->form();
        $form['Organization[perimeterDepartmentCodes]'] = ['75', '93'];
        $client->submit($form);
        $crawler = $client->followRedirect();

        // Le contour est recalculé dès l'enregistrement : c'est la réunion des deux départements
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('La synchronisation de la géométrie a été effectuée avec succès.', $crawler->filter('.alert-success')->text());
        $this->assertCount(0, $crawler->filter('.alert-danger'));
        $this->assertStringContainsString('75, 93 (dir)', $crawler->filter(\sprintf('tr[data-id="%s"]', OrganizationFixture::SEINE_SAINT_DENIS_ID))->text());
        $this->assertTrue($organizationRepository->canInterveneOnGeometry(OrganizationFixture::SEINE_SAINT_DENIS_ID, $pointInParis));
        $this->assertTrue($organizationRepository->canInterveneOnGeometry(OrganizationFixture::SEINE_SAINT_DENIS_ID, $pointInSeineSaintDenis));

        // La mise à jour des contours repart des départements de la DIR
        $link = $crawler
            ->filter(\sprintf('a[href*="crudAction=syncGeometrieForOrganization"][href*="entityId=%s"]', OrganizationFixture::SEINE_SAINT_DENIS_ID))
            ->first()
            ->link();
        $client->click($link);
        $crawler = $client->followRedirect();

        $this->assertStringContainsString('La synchronisation de la géométrie a été effectuée avec succès.', $crawler->filter('.alert-success')->text());
        $this->assertTrue($organizationRepository->canInterveneOnGeometry(OrganizationFixture::SEINE_SAINT_DENIS_ID, $pointInParis));

        // Les départements ne valent que pour une DIR : ils sont vidés quand l'organisation change de type
        $crawler = $client->request('GET', $editUrl);
        $form = $crawler->selectButton('Enregistrer et quitter')->form();
        $this->assertSame(['75', '93'], $form['Organization[perimeterDepartmentCodes]']->getValue());
        $form['Organization[codeType]'] = 'departement';
        $client->submit($form);
        $crawler = $client->followRedirect();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('93 (departement)', $crawler->filter(\sprintf('tr[data-id="%s"]', OrganizationFixture::SEINE_SAINT_DENIS_ID))->text());

        $crawler = $client->request('GET', $editUrl);
        $this->assertSame([], $crawler->selectButton('Enregistrer et quitter')->form()['Organization[perimeterDepartmentCodes]']->getValue());
    }

    public function testSyncGeometryForDirWithoutBoundaries(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);

        // DIR sans SIRET, dont le périmètre cite un département absent de fr_collectivity
        static::getContainer()->get('doctrine.dbal.default_connection')->executeStatement(
            'UPDATE organization SET code_type = :type, perimeter_department_codes = :codes WHERE uuid = :uuid',
            ['type' => 'dir', 'codes' => '31,93', 'uuid' => OrganizationFixture::DIALOG_ORG_ID],
        );

        $crawler = $client->request('GET', '/admin?crudAction=index&crudControllerFqcn=App%5CInfrastructure%5CController%5CAdmin%5COrganizationCrudController');
        $this->assertResponseIsSuccessful();

        $link = $crawler
            ->filter(\sprintf('a[href*="crudAction=syncGeometrieForOrganization"][href*="entityId=%s"]', OrganizationFixture::DIALOG_ORG_ID))
            ->first()
            ->link();
        $client->click($link);
        $crawler = $client->followRedirect();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'Aucun contour géographique n\'a pu être calculé pour les départements 31, 93.',
            $crawler->filter('.alert-danger')->text(),
        );
        $this->assertCount(0, $crawler->filter('.alert-success'));
    }
}
