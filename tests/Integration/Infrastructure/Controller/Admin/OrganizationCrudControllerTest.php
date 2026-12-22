<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Admin;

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
}
