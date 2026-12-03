<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Regulation\Fragments;

use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Infrastructure\Persistence\Doctrine\Fixtures\RegulationOrderRecordFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;

final class SaveWebsiteUrlControllerTest extends AbstractWebTestCase
{
    public function testAddEditAndRemoveWebsiteUrl(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);

        // La page d'un arrêté ZFE propose d'ajouter le lien
        $crawler = $client->request('GET', '/regulations/' . $uuid);
        $this->assertResponseStatusCodeSame(200);
        $block = $crawler->filter('[data-testid="website_url"]');
        $this->assertSame('Site de la collectivité', $block->filter('h3')->text());
        $this->assertCount(0, $block->filter('a'));

        $crawler = $client->submit($block->selectButton('Ajouter un lien')->form());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $form = $crawler->selectButton('Valider')->form();
        $form['website_url_form[websiteUrl]'] = 'https://www.exemple.fr/zfe';
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(200);

        // Brouillon : seul le bloc est re-rendu, le bouton de publication ne change pas
        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertEquals([['replace', 'block_website_url']], $streams);
        $link = $crawler->filter('turbo-stream[target="block_website_url"] a');
        $this->assertSame('https://www.exemple.fr/zfe', $link->attr('href'));
        $this->assertSame('www.exemple.fr/zfe', $link->text());

        // Le lien est enregistré : la page de l'arrêté l'affiche et permet de le modifier
        $crawler = $client->request('GET', '/regulations/' . $uuid);
        $block = $crawler->filter('[data-testid="website_url"]');
        $this->assertSame('https://www.exemple.fr/zfe', $block->filter('a')->attr('href'));

        $crawler = $client->submit($block->filter('form')->form());
        $form = $crawler->selectButton('Valider')->form();
        $this->assertSame('https://www.exemple.fr/zfe', $form['website_url_form[websiteUrl]']->getValue());

        // Un lien vidé est supprimé
        $form['website_url_form[websiteUrl]'] = '';
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('turbo-stream[target="block_website_url"] a'));
        $this->assertCount(1, $crawler->filter('turbo-stream[target="block_website_url"]')->selectButton('Ajouter un lien'));
    }

    public function testPublishedRegulationGetsChangesToPublish(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);

        // Arrêté publié des fixtures, passé en ZFE
        $crawler = $client->request('GET', '/_fragment/regulations/general_info/form/' . RegulationOrderRecordFixture::UUID_PUBLISHED);
        $form = $crawler->selectButton('Valider')->form();
        $form['general_info_form[subject]'] = RegulationSubjectEnum::ZFE->value;
        $client->submit($form);
        $this->assertResponseStatusCodeSame(200);

        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PUBLISHED . '/website_url/form');
        $form = $crawler->selectButton('Valider')->form();
        $form['website_url_form[websiteUrl]'] = 'https://www.exemple.fr/zfe';
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(200);

        // Le lien modifie un arrêté déjà publié : la modification reste à publier
        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertEquals([
            ['replace', 'block_website_url'],
            ['update', 'block_publication'],
        ], $streams);
        $this->assertSame('Publier les modifications', $crawler->filter('turbo-stream[target="block_publication"] button')->text());
    }

    public function testUrlWithoutProtocolIsCompleted(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/website_url/form');

        $form = $crawler->selectButton('Valider')->form();
        $form['website_url_form[websiteUrl]'] = 'www.exemple.fr/zfe';
        $crawler = $client->submit($form);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('https://www.exemple.fr/zfe', $crawler->filter('turbo-stream[target="block_website_url"] a')->attr('href'));
    }

    public function testInvalidUrl(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/website_url/form');

        $form = $crawler->selectButton('Valider')->form();
        $form['website_url_form[websiteUrl]'] = 'pas une adresse';
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur n\'est pas une URL valide.', $crawler->filter('#website_url_form_websiteUrl_error')->text());

        $form = $crawler->selectButton('Valider')->form();
        $form['website_url_form[websiteUrl]'] = 'https://www.exemple.fr/' . str_repeat('a', 240);
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 255 caractères.', $crawler->filter('#website_url_form_websiteUrl_error')->text());
    }

    public function testFormLevelErrorsAreDisplayed(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/website_url/form');

        // Une erreur qui ne porte sur aucun champ affiché (ici un champ inattendu) remonte au niveau du formulaire
        $form = $crawler->selectButton('Valider')->form();
        $values = $form->getPhpValues();
        $values['website_url_form']['websiteUrl'] = 'https://www.exemple.fr/zfe';
        $values['website_url_form']['unexpected'] = '1';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(
            'Ce formulaire ne doit pas contenir de champs supplémentaires.',
            $crawler->filter('[data-testid="website_url"] form')->text(),
        );
    }

    public function testBlockOnlyExistsForZfeRegulations(): void
    {
        $client = $this->login();

        $crawler = $client->request('GET', '/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL);
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $crawler->filter('[data-testid="website_url"]'));

        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/website_url/form');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testCannotAccessBecauseDifferentOrganization(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        self::ensureKernelShutdown();

        $client = $this->login(UserFixture::OTHER_ORG_USER_EMAIL);
        $client->request('GET', '/_fragment/regulations/' . $uuid . '/website_url/form');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testRegulationOrderRecordNotFound(): void
    {
        $client = $this->login();
        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_DOES_NOT_EXIST . '/website_url/form');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testWithoutAuthenticatedUser(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/website_url/form');
        $this->assertResponseRedirects('http://localhost/login', 302);
    }
}
