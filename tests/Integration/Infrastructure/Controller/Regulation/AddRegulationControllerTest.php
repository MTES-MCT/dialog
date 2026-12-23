<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Regulation;

use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Fixtures\OrganizationFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\RegulationOrderFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;

final class AddRegulationControllerTest extends AbstractWebTestCase
{
    public function testAdd(): void
    {
        $email = UserFixture::DEPARTMENT_93_USER_EMAIL;
        $client = $this->login($email);
        $crawler = $client->request('GET', '/regulations/add');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertSame('Nouvel arrêté', $crawler->filter('h2')->text());
        $this->assertMetaTitle('Nouvel arrêté - DiaLog', $crawler);

        $this->assertSame('Brouillon', $crawler->filter('[data-testid="status-badge"]')->text());
        $this->assertSame('', $crawler->selectButton('Publier')->attr('disabled'));
        $this->assertSame('', $crawler->selectButton('Dupliquer')->attr('disabled'));
        $deleteLink = $crawler->selectLink('Supprimer');
        $this->assertSame('http://localhost/regulations', $deleteLink->link()->getUri());

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();

        /** @var UserRepositoryInterface */
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);
        $this->assertEquals(new \DateTimeImmutable('2024-06-07'), $userRepository->findOneByEmail($email)->getLastActiveAt());

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['general_info_form']['identifier'] = 'F022023';
        $values['general_info_form']['organization'] = OrganizationFixture::SEINE_SAINT_DENIS_ID;
        $values['general_info_form']['title'] = 'Interdiction de circuler dans Paris';
        $values['general_info_form']['category'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $values['general_info_form']['subject'] = RegulationSubjectEnum::OTHER->value;
        $values['general_info_form']['otherCategoryText'] = 'Trou en formation';
        $values['general_info_form']['regulationOrderTemplateUuid'] = 'ba023736-35f6-49f4-a118-dc94f90ef42e';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(303);
        // Filled with DateUtilsMock::getNow()
        $this->assertEquals(new \DateTimeImmutable('2023-06-09'), $userRepository->findOneByEmail($email)->getLastActiveAt());

        $crawler = $client->followRedirect();
        $this->assertResponseStatusCodeSame(200);
        $this->assertRouteSame('app_regulation_detail');
        $this->assertSame('Créé le 09/06/2023 à 01h00 par Mathieu MARCHOIS', $crawler->filter('[data-testid="history"]')->text());
    }

    public function testSubjectComesBeforeCategoryAndImpliesIt(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');
        $this->assertResponseStatusCodeSame(200);

        // L'objet de l'arrêté est saisi avant sa nature
        $selectIds = $crawler->filter('form[name="general_info_form"] select')->extract(['id']);
        $this->assertLessThan(
            array_search('general_info_form_category', $selectIds, true),
            array_search('general_info_form_subject', $selectIds, true),
        );

        // Chaque objet porte la nature qui s'en déduit (lue par le contrôleur subject-category)
        $subjectOptions = $crawler->filter('#general_info_form_subject option')->extract(['_text', 'value', 'data-category']);
        $this->assertSame([
            ['Sélectionner l\'objet de l\'arrêté', '', ''],
            ['Travaux', 'roadMaintenance', 'temporaryRegulation'],
            ['Incident ou péril', 'incident', 'temporaryRegulation'],
            ['Évènement', 'event', 'temporaryRegulation'],
            ['Viabilité hivernale', 'winterMaintenance', 'temporaryRegulation'],
            ['Zone à faibles émissions (ZFE)', 'zfe', 'temporaryRegulation'],
            ['Réglementation permanente', 'permanentRegulation', 'permanentRegulation'],
            ['Autre', 'other', ''],
        ], $subjectOptions);

        $categoryOptions = $crawler->filter('#general_info_form_category option')->extract(['_text', 'value']);
        $this->assertSame([
            ['Sélectionner la nature de l\'arrếté', ''],
            ['Permanent', 'permanentRegulation'],
            ['Temporaire', 'temporaryRegulation'],
        ], $categoryOptions);
    }

    public function testAddPermanentRegulation(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $form['general_info_form[identifier]'] = 'F2023/permanent';
        $form['general_info_form[organization]'] = OrganizationFixture::SEINE_SAINT_DENIS_ID;
        $form['general_info_form[title]'] = 'Zone 30 dans le centre-ville';
        $form['general_info_form[subject]'] = RegulationSubjectEnum::PERMANENT_REGULATION->value;
        $form['general_info_form[category]'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;

        $client->submit($form);
        $this->assertResponseStatusCodeSame(303);

        $crawler = $client->followRedirect();
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringContainsString('Type de réglementation : Réglementation permanente', $crawler->filter('[data-testid="general_info"]')->text());
    }

    public function testZfeMustBeTemporary(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $form['general_info_form[identifier]'] = 'ZFE/2023';
        $form['general_info_form[organization]'] = OrganizationFixture::SEINE_SAINT_DENIS_ID;
        $form['general_info_form[title]'] = 'Zone à faibles émissions';
        $form['general_info_form[subject]'] = RegulationSubjectEnum::ZFE->value;
        $form['general_info_form[category]'] = RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;

        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Les arrêtés ZFE sont obligatoirement temporaires.', $crawler->filter('#general_info_form_category_error')->text());

        $form = $crawler->selectButton('Continuer')->form();
        $form['general_info_form[category]'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $client->submit($form);
        $this->assertResponseStatusCodeSame(303);

        $crawler = $client->followRedirect();
        $this->assertStringContainsString('Type de réglementation : Zone à faibles émissions (ZFE)', $crawler->filter('[data-testid="general_info"]')->text());
    }

    public function testWithDefaultIdentifier(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['general_info_form']['organization'] = OrganizationFixture::DIALOG_ORG_ID;
        $values['general_info_form']['title'] = 'Interdiction de circuler dans Paris';
        $values['general_info_form']['category'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $values['general_info_form']['subject'] = RegulationSubjectEnum::OTHER->value;
        $values['general_info_form']['otherCategoryText'] = 'Trou en formation';
        $values['general_info_form']['regulationOrderTemplateUuid'] = 'ba023736-35f6-49f4-a118-dc94f90ef42e';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(303);
        $this->assertEquals('2023-06-0001', $values['general_info_form']['identifier']);
    }

    public function testEmptyData(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $form['general_info_form[category]'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $form['general_info_form[subject]'] = RegulationSubjectEnum::OTHER->value;
        $form['general_info_form[otherCategoryText]'] = '';

        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#general_info_form_otherCategoryText_error')->text());
    }

    public function testOtherCategoryTextMissing(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#general_info_form_title_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide. Cette valeur doit être l\'un des choix proposés.', $crawler->filter('#general_info_form_category_error')->text());
    }

    public function testTemplateFieldStaysUsableAfterValidationError(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');
        $initialOptions = $crawler->filter('#general_info_form_regulationOrderTemplateUuid option')->extract(['_text', 'value']);
        $this->assertSame(['Sélectionner un modèle d\'arrêté', ''], $initialOptions[0]);

        // Soumission en erreur (intitulé vide), sans modèle sélectionné
        $crawler = $client->submit($crawler->selectButton('Continuer')->form());
        $this->assertResponseStatusCodeSame(422);

        // Le champ garde son libellé, ses choix et son caractère facultatif : il ne bloque pas une nouvelle soumission
        $select = $crawler->filter('#general_info_form_regulationOrderTemplateUuid');
        $this->assertNull($select->attr('required'));
        $this->assertStringStartsWith('Modèle de l\'arrêté', $crawler->filter('label[for="general_info_form_regulationOrderTemplateUuid"]')->text());
        $this->assertSame($initialOptions, $select->filter('option')->extract(['_text', 'value']));
    }

    public function testTemplateLoadedClientSideIsKeptAfterValidationError(): void
    {
        // Seuls les modèles de la première organisation de l'utilisateur sont chargés avec la page :
        // ceux d'une autre organisation le sont côté client, au changement d'organisation.
        $templateUuid = '54eacea0-e1e0-4823-828d-3eae72b76da8';
        $globalTemplateUuid = 'ba023736-35f6-49f4-a118-dc94f90ef42e';

        $client = $this->login(UserFixture::OTHER_ORG_USER_EMAIL);
        $crawler = $client->request('GET', '/regulations/add');
        $this->assertSame(
            ['', $globalTemplateUuid],
            $crawler->filter('#general_info_form_regulationOrderTemplateUuid option')->extract(['value']),
        );

        // Soumission en erreur (intitulé vide) avec un modèle absent des choix initiaux
        $form = $crawler->selectButton('Continuer')->form();
        $values = $form->getPhpValues();
        $values['general_info_form']['regulationOrderTemplateUuid'] = $templateUuid;
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(422);

        // Le modèle soumis est accepté et reste sélectionné, à la suite des choix initiaux
        $select = $crawler->filter('#general_info_form_regulationOrderTemplateUuid');
        $this->assertCount(0, $crawler->filter('#general_info_form_regulationOrderTemplateUuid_error'));
        $this->assertSame(['', $globalTemplateUuid, $templateUuid], $select->filter('option')->extract(['value']));
        $this->assertSame([$templateUuid], $select->filter('option[selected]')->extract(['value']));
    }

    public function testAddWithAnAlreadyExistingIdentifier(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $identifier = RegulationOrderFixture::TYPICAL_IDENTIFIER;
        $form['general_info_form[identifier]'] = $identifier;
        $form['general_info_form[organization]'] = OrganizationFixture::SEINE_SAINT_DENIS_ID;
        $form['general_info_form[title]'] = 'Travaux';
        $form['general_info_form[category]'] = RegulationOrderCategoryEnum::TEMPORARY_REGULATION->value;
        $form['general_info_form[subject]'] = RegulationSubjectEnum::ROAD_MAINTENANCE->value;

        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(\sprintf('Un arrêté avec l\'identifiant "%s" existe déjà. Veuillez saisir un autre identifiant.', $identifier), $crawler->filter('#general_info_form_identifier_error')->text());
    }

    public function testCancel(): void
    {
        $client = $this->login();
        $client->request('GET', '/regulations/add');
        $this->assertResponseStatusCodeSame(200);

        $client->clickLink('Annuler');
        $this->assertResponseStatusCodeSame(200);
        $this->assertRouteSame('app_regulations_list');
    }

    public function testFieldsTooLong(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/regulations/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Continuer');
        $form = $saveButton->form();
        $form['general_info_form[identifier]'] = str_repeat('a', 61);
        $form['general_info_form[title]'] = str_repeat('a', 256);
        $form['general_info_form[otherCategoryText]'] = str_repeat('a', 101);

        $crawler = $client->submit($form);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 60 caractères.', $crawler->filter('#general_info_form_identifier_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 255 caractères.', $crawler->filter('#general_info_form_title_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 100 caractères.', $crawler->filter('#general_info_form_otherCategoryText_error')->text());
    }

    public function testWithoutAuthenticatedUser(): void
    {
        $client = static::createClient();
        $client->request('GET', '/regulations/add');
        $this->assertResponseRedirects('http://localhost/login', 302);
    }
}
