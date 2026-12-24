<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Controller\Regulation\Fragments;

use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Infrastructure\Persistence\Doctrine\Fixtures\MeasureFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\RegulationOrderRecordFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\StorageAreaFixture;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AddMeasureControllerTest extends AbstractWebTestCase
{
    /**
     * @return array<string, mixed> valeurs d'une mesure ZFE valide : circulation interdite aux
     *                              Crit'Air 4 et 5 sur une ville entière
     */
    private function zfeMeasureValues(array $values): array
    {
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['critair'];
        $values['measure_form']['vehicleSet']['critairTypes'] = ['critair4', 'critair5'];
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '0';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-31';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '23';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '59';
        $values['measure_form']['locations'][0]['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['cityLabel'] = 'Saint-Ouen-sur-Seine';

        return $values;
    }

    public function testZfeFormOnlyOffersZfeChoices(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame(
            ['', 'noEntry', 'parkingProhibited'],
            $crawler->filter('select[name="measure_form[type]"] > option')->extract(['value']),
        );
        $this->assertSame(
            ['', 'wholeCity', 'zone'],
            $crawler->filter('select[name="measure_form[locations][0][roadType]"] > option')->extract(['value']),
        );
        // Pas de choix « tous les véhicules » : une ZFE vise toujours certains véhicules
        $allVehicles = $crawler->filter('input[name="measure_form[vehicleSet][allVehicles]"]');
        $this->assertSame([['hidden', 'no']], $allVehicles->extract(['type', 'value']));

        // Les catégories Crit'Air sont toujours demandées (type « critair » implicite), 4 et 5 pré-cochées
        $restrictedTypes = $crawler->filter('input[name="measure_form[vehicleSet][restrictedTypes][]"]');
        $this->assertSame(['hidden', 'critair'], $restrictedTypes->extract(['type', 'value'])[0]);
        $critairFieldset = $crawler->filter('#measure_form_vehicleSet-critairTypes-fieldset');
        $this->assertNull($critairFieldset->attr('hidden'));
        $this->assertNull($critairFieldset->attr('disabled'));
        $this->assertSame(
            ['critair5', 'critair4'],
            $critairFieldset->filter('input[checked]')->extract(['value']),
        );
        $this->assertStringContainsString('0 (Véhicule électrique)', $critairFieldset->text());

        // Puis les catégories de véhicules, sans poids ni gabarit à préciser
        $this->assertSame(
            ['Véhicules particuliers', 'Véhicules utilitaires légers', 'Poids-lourds', 'Autobus et autocars', '2, 3, 4 roues à moteur', 'Autres'],
            $crawler->filter('#measure_form_vehicleSet-restrictedTypes-legend')->closest('fieldset')->filter('.fr-tag')->each(fn ($node) => $node->text()),
        );
        $this->assertSame(
            ['passengerCar', 'lightCommercialVehicle', 'heavyGoodsVehicle', 'bus', 'motorcycle', 'other'],
            $restrictedTypes->reduce(fn ($node) => $node->attr('type') === 'checkbox')->extract(['value']),
        );
        $this->assertCount(0, $crawler->filter('[name="measure_form[vehicleSet][heavyweightMaxWeight]"]'));
        $this->assertCount(0, $crawler->filter('[name="measure_form[vehicleSet][maxWidth]"]'));

        // Dérogations propres aux ZFE, les dérogations nationales étant pré-cochées
        $exemptedTypes = $crawler->filter('input[name="measure_form[vehicleSet][exemptedTypes][]"]');
        $this->assertSame(
            ['military', 'emergencyServices', 'lowEmissionPublicTransport', 'disabledWithPermit', 'zfePass', 'other'],
            $exemptedTypes->extract(['value']),
        );
        $this->assertSame(
            ['military', 'emergencyServices', 'lowEmissionPublicTransport', 'disabledWithPermit'],
            $exemptedTypes->reduce(fn ($node) => $node->attr('checked') !== null)->extract(['value']),
        );
        $exemptionsFieldset = $crawler->filter('#measure_form_vehicleSet-exemptedTypes-legend')->closest('fieldset');
        $this->assertSame(
            ['Véhicules du ministère de la Défense', 'Véhicules d\'intérêt général', 'Transports en commun à faibles émissions', 'Carte mobilité inclusion stationnement', 'Pass ZFE', 'Autres'],
            $exemptionsFieldset->filter('.fr-tag')->each(fn ($node) => $node->text()),
        );
        // Le bloc « Sauf... » est ouvert d'emblée
        $this->assertNull($exemptionsFieldset->closest('[data-form-reveal-target="section"]')->attr('hidden'));
    }

    public function testAddZfeMeasure(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/add');
        $form = $crawler->selectButton('Valider')->form();

        $values = $this->zfeMeasureValues($form->getPhpValues());
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['critair', 'passengerCar', 'heavyGoodsVehicle', 'other'];
        $values['measure_form']['vehicleSet']['otherRestrictedTypeText'] = 'Engins de chantier';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);
        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertContains(['append', 'measure_list'], $streams);

        // Un poids-lourd de ZFE est un véhicule de plus de 3,5 tonnes : le poids n'est pas demandé.
        // Les dérogations nationales, pré-cochées, sont enregistrées avec la mesure.
        $this->assertStringContainsString(
            'pour les véhicules de plus de 3,5 tonnes, véhicules particuliers, Engins de chantier, Crit\'Air 4 et Crit\'Air 5,'
            . ' sauf véhicules du ministère de la défense, véhicules d\'urgence, transports en commun à faibles émissions'
            . ' et titulaires de la carte mobilité inclusion stationnement',
            $crawler->filter('turbo-stream[target="measure_list"]')->text(),
        );
    }

    public function testZfeMeasureExemptions(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/add');
        $form = $crawler->selectButton('Valider')->form();

        // Les dérogations des autres arrêtés ne sont pas proposées en ZFE
        $values = $this->zfeMeasureValues($form->getPhpValues());
        $values['measure_form']['vehicleSet']['exemptedTypes'] = ['zfePass', 'taxi'];
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_vehicleSet_exemptedTypes_error')->text());

        // Une dérogation locale et une dérogation décrite en toutes lettres ; plus aucune dérogation nationale
        $values['measure_form']['vehicleSet']['exemptedTypes'] = ['zfePass', 'other'];
        $values['measure_form']['vehicleSet']['otherExemptedTypeText'] = 'Véhicules de collection';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringContainsString(
            'Crit\'Air 4 et Crit\'Air 5, sauf Pass ZFE et véhicules de collection',
            $crawler->filter('turbo-stream[target="measure_list"]')->text(),
        );
    }

    public function testZfeChoicesStayEditableWhenRegulationIsNoLongerZfe(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/add');
        $form = $crawler->selectButton('Valider')->form();

        $values = $this->zfeMeasureValues($form->getPhpValues());
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['critair', 'passengerCar'];
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(200);
        $measureUuid = substr($crawler->filter('turbo-stream[target="measure_list"] turbo-frame')->attr('id'), \strlen('block_measure_'));

        // L'arrêté n'est plus une ZFE
        $crawler = $client->request('GET', '/_fragment/regulations/general_info/form/' . $uuid);
        $form = $crawler->selectButton('Valider')->form();
        $form['general_info_form[subject]'] = RegulationSubjectEnum::EVENT->value;
        $client->submit($form);
        $this->assertResponseStatusCodeSame(200);

        // Sa mesure garde les choix propres aux ZFE qu'elle porte déjà, parmi les choix habituels
        $formName = 'measure_form_' . $measureUuid;
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/' . $measureUuid . '/form');
        $this->assertResponseStatusCodeSame(200);
        $checked = fn (string $field): array => $crawler
            ->filter('input[name="' . $formName . '[vehicleSet][' . $field . '][]"]')
            ->reduce(fn ($node) => $node->attr('checked') !== null)
            ->extract(['value']);

        $this->assertSame(['critair', 'passengerCar'], $checked('restrictedTypes'));
        $this->assertSame(['emergencyServices', 'military', 'lowEmissionPublicTransport', 'disabledWithPermit'], $checked('exemptedTypes'));
        $this->assertContains('taxi', $crawler->filter('input[name="' . $formName . '[vehicleSet][exemptedTypes][]"]')->extract(['value']));
        $this->assertNotContains('zfePass', $crawler->filter('input[name="' . $formName . '[vehicleSet][exemptedTypes][]"]')->extract(['value']));
    }

    public function testOtherVehiclesAreDescribedInATextarea(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $this->assertCount(1, $crawler->filter('textarea[name="measure_form[vehicleSet][otherRestrictedTypeText]"]'));
        $this->assertCount(1, $crawler->filter('textarea[name="measure_form[vehicleSet][otherExemptedTypeText]"]'));

        $crawler = $client->request('GET', '/_fragment/regulations/' . $this->createZfeRegulation($client) . '/measure/add');
        $this->assertCount(1, $crawler->filter('textarea[name="measure_form[vehicleSet][otherRestrictedTypeText]"]'));
        $this->assertCount(1, $crawler->filter('textarea[name="measure_form[vehicleSet][otherExemptedTypeText]"]'));
    }

    public function testZfeMeasureRefusesAllVehicles(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/add');
        $form = $crawler->selectButton('Valider')->form();

        $values = $this->zfeMeasureValues($form->getPhpValues());
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Un arrêté ZFE doit préciser les véhicules concernés.', $crawler->filter('#measure_form_vehicleSet_allVehicles_error')->text());
    }

    public function testZfeMeasureRefusesOtherTypesAndRoads(): void
    {
        $client = $this->login();
        $uuid = $this->createZfeRegulation($client);
        $crawler = $client->request('GET', '/_fragment/regulations/' . $uuid . '/measure/add');
        $form = $crawler->selectButton('Valider')->form();

        $values = $this->zfeMeasureValues($form->getPhpValues());
        $values['measure_form']['type'] = 'speedLimitation';
        $values['measure_form']['maxSpeed'] = '30';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_type_error')->text());
        $this->assertSame('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_locations_0_roadType_error')->text());
    }

    public function testCritairIsNotOfferedOutsideZfe(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame(
            ['heavyGoodsVehicle', 'dimensions', 'hazardousMaterials', 'other'],
            $crawler->filter('input[name="measure_form[vehicleSet][restrictedTypes][]"]')->extract(['value']),
        );
        // Ni les dérogations propres aux ZFE
        $this->assertSame(
            ['commercial', 'emergencyServices', 'bicycle', 'pedestrians', 'taxi', 'carSharing', 'roadMaintenanceOrConstruction', 'cityLogistics', 'police', 'desserteLocale', 'localResident', 'other'],
            $crawler->filter('input[name="measure_form[vehicleSet][exemptedTypes][]"]')->extract(['value']),
        );

        $form = $crawler->selectButton('Valider')->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['critair'];
        $values['measure_form']['vehicleSet']['critairTypes'] = ['critair4'];

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_vehicleSet_restrictedTypes_error')->text());
    }

    public function testInvalidBlank(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertSame('Mesure', $crawler->filter('h3')->text());

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'] = []; // Remove the default empty location form

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide. Cette valeur doit être l\'un des choix proposés.', $crawler->filter('#measure_form_type_error')->text());
        $this->assertSame('Veuillez définir une ou plusieurs localisations.', $crawler->filter('#measure_form_locations_error')->text());
    }

    public function testInvalidLaneBlankCityCode(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertSame('Mesure', $crawler->filter('h3')->text());

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = ''; // Blank
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Manual Input';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Veuillez choisir une ville ou un code postal parmi la liste.', $crawler->filter('#measure_form_locations_0_namedStreet_cityLabel_error')->text());
    }

    public function testInvalidDepartmentalRoad(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();
        $this->assertSame('Mesure', $crawler->filter('h3')->text());

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['departmentalRoad']['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['departmentalRoad']['administrator'] = '';
        $values['measure_form']['locations'][0]['departmentalRoad']['roadNumber'] = '';
        $values['measure_form']['locations'][0]['departmentalRoad']['fromPointNumber'] = '';
        $values['measure_form']['locations'][0]['departmentalRoad']['toPointNumber'] = '';
        $values['measure_form']['locations'][0]['departmentalRoad']['fromSide'] = 'A';
        $values['measure_form']['locations'][0]['departmentalRoad']['toSide'] = 'A';
        $values['measure_form']['locations'][0]['departmentalRoad']['fromAbscissa'] = 'A';
        $values['measure_form']['locations'][0]['departmentalRoad']['toAbscissa'] = 'A';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_departmentalRoad_roadNumber_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_departmentalRoad_administrator_error')->text());
        $this->assertSame('Veuillez choisir un PR parmi la liste.', $crawler->filter('#measure_form_locations_0_departmentalRoad_fromPointNumberWithDepartmentCodeLabel_error')->text());
        $this->assertSame('Veuillez choisir un PR parmi la liste.', $crawler->filter('#measure_form_locations_0_departmentalRoad_toPointNumberWithDepartmentCodeLabel_error')->text());
        $this->assertSame('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_locations_0_departmentalRoad_fromSide_error')->text());
        $this->assertSame('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_locations_0_departmentalRoad_toSide_error')->text());
        $this->assertSame('Cette valeur n\'est pas un entier valide.', $crawler->filter('#measure_form_locations_0_departmentalRoad_fromAbscissa_error')->text());
        $this->assertSame('Cette valeur n\'est pas un entier valide.', $crawler->filter('#measure_form_locations_0_departmentalRoad_toAbscissa_error')->text());
    }

    public function testInvalidCertainDaysWithoutApplicableDays(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['periods'][0]['recurrenceType'] = 'certainDays';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_periods_0_dailyRange_applicableDays_error')->text());
    }

    public function testAdd(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['heavyGoodsVehicle', 'dimensions', 'other'];
        $values['measure_form']['vehicleSet']['otherRestrictedTypeText'] = 'Matières dangereuses';
        $values['measure_form']['vehicleSet']['exemptedTypes'] = ['commercial', 'other'];
        $values['measure_form']['vehicleSet']['otherExemptedTypeText'] = 'Déchets industriels';
        $values['measure_form']['vehicleSet']['heavyweightMaxWeight'] = 3.5;
        $values['measure_form']['vehicleSet']['maxWidth'] = 0.0; // Zero OK
        $values['measure_form']['vehicleSet']['maxLength'] = -0; // Zero OK
        $values['measure_form']['vehicleSet']['maxHeight'] = '2.50';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'certainDays';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['dailyRange']['applicableDays'] = ['monday'];
        $values['measure_form']['periods'][0]['timeSlots'][0]['startTime']['hour'] = '8';
        $values['measure_form']['periods'][0]['timeSlots'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['timeSlots'][0]['endTime']['hour'] = '20';
        $values['measure_form']['periods'][0]['timeSlots'][0]['endTime']['minute'] = '0';

        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '93070_0074';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Rue Ardoin';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);

        $this->assertEquals([
            ['replace', 'measure_' . MeasureFixture::UUID_PERMANENT_ONLY_ONE . '_delete_button'],
            ['append', 'measure_list'],
            ['replace', 'block_measure'],
            ['replace', 'block_export'],
            ['update', 'block_publication'],
        ], $streams);

        $addMeasureBtn = $crawler->filter('turbo-stream[target=block_measure]')->selectButton('Ajouter une mesure');
        $this->assertSame('http://localhost/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add', $addMeasureBtn->form()->getUri());
    }

    /**
     * Valeurs d'une mesure « Sens unique » sur la Rue Ardoin (voie entière), au sens près.
     */
    private function oneWayMeasureValues(array $values, string $direction): array
    {
        $values['measure_form']['type'] = 'oneWay';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '93070_0074';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Rue Ardoin';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = $direction;

        return $values;
    }

    public function testAddOneWay(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        // Le type est proposé, et le formulaire porte le contrôleur qui retire « Double sens »
        $this->assertContains('oneWay', $crawler->filter('#measure_form_type option')->extract(['value']));
        $this->assertSame('type', $crawler->filter('#measure_form_type')->attr('data-one-way-direction-target'));
        $this->assertSame('direction', $crawler->filter('#measure_form_locations_0_namedStreet_direction')->attr('data-one-way-direction-target'));
        $this->assertSame('direction', $crawler->filter('#measure_form_locations_0_departmentalRoad_direction')->attr('data-one-way-direction-target'));
        // Libellés du select « Sens concerné », tels que sur la maquette
        $this->assertSame(
            ['Double sens', 'A vers B', 'B vers A'],
            $crawler->filter('#measure_form_locations_0_namedStreet_direction option')->each(fn ($option) => $option->text()),
        );

        $form = $crawler->selectButton('Valider')->form();
        $values = $this->oneWayMeasureValues($form->getPhpValues(), DirectionEnum::A_TO_B->value);

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $measure = $crawler->filter('turbo-stream[target=measure_list] [data-testid="measure"]');
        $this->assertSame('Sens unique', $measure->filter('h3')->text());
        $this->assertCount(1, $measure->filter('.app-card--measure-oneWay .fr-icon-x-one-way-circle'));
        $this->assertSame('Rue Ardoin à Saint-Ouen-sur-Seine', $measure->filter('[data-location-uuid]')->text());
        $this->assertSame('A_TO_B', $measure->filter('input[id^="location-geometry-"]')->attr('data-direction'));
    }

    public function testAddOneWayRefusesBothDirections(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $form = $crawler->selectButton('Valider')->form();
        $values = $this->oneWayMeasureValues($form->getPhpValues(), DirectionEnum::BOTH->value);

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(
            'Un sens unique ne s\'applique que dans un sens : choisissez « A vers B » ou « B vers A ».',
            $crawler->filter('#measure_form_locations_0_namedStreet_direction_error')->text(),
        );
    }

    public function testAddWholeCity(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['namedStreet']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['namedStreet']['roadBanId'] = '93070_0074';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['namedStreet']['roadName'] = 'Rue Ardoin';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertContains(['append', 'measure_list'], $streams);
    }

    public function testAddWholeCityWithDepartmentalRoadException(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['administrator'] = 'Ardèche';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['roadNumber'] = 'D906';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['fromPointNumber'] = '34';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['fromSide'] = 'U';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['fromAbscissa'] = '100';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['toPointNumber'] = '35';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['toSide'] = 'U';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['toAbscissa'] = '650';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertContains(['append', 'measure_list'], $streams);
        $this->assertStringContainsString(
            'D906 (Ardèche) du PR 34+100 (côté U) au PR 35+650 (côté U)',
            $crawler->filter('.app-whole-city-exceptions')->text(),
        );
    }

    public function testAddWholeCityWithZoneException(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['zone']['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['zone']['label'] = 'Quartier de la Rue Ardoin';
        // Périmètre autour de la Rue Ardoin à Saint-Ouen-sur-Seine (93070)
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['zone']['geometry'] = '{"type":"Polygon","coordinates":[[[2.325,48.9125],[2.331,48.9125],[2.331,48.9152],[2.325,48.9152],[2.325,48.9125]]]}';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertContains(['append', 'measure_list'], $streams);
        $this->assertStringContainsString(
            'Quartier de la Rue Ardoin',
            $crawler->filter('.app-whole-city-exceptions')->text(),
        );
    }

    public function testAddWholeCityWithFailingNumberedRoadExceptionShowsVisibleError(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['administrator'] = 'Ardèche';
        // Section non géolocalisable (mêmes données que le cas d'échec au niveau localisation)
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['roadNumber'] = 'D110';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['fromPointNumber'] = '6';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['fromSide'] = 'D';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['fromAbscissa'] = 100;
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['toPointNumber'] = '15';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['toSide'] = 'D';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['departmentalRoad']['toAbscissa'] = 650;

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        // L'erreur doit être visible sur le champ de l'exception, pas sur le sous-formulaire
        // masqué de la localisation.
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith(
            'La géolocalisation de la route entre ces points de repère a échoué',
            $crawler->filter('#measure_form_locations_0_wholeCity_exceptions_0_departmentalRoad_roadNumber_error')->text(),
        );
    }

    public function testAddWholeCityWithZoneExceptionWithoutStreets(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['roadType'] = 'wholeCity';
        $values['measure_form']['locations'][0]['wholeCity']['cityCode'] = '93070';
        $values['measure_form']['locations'][0]['wholeCity']['cityLabel'] = 'Saint-Ouen-sur-Seine';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['zone']['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['zone']['label'] = 'Zone sans rue';
        // Périmètre au milieu d'un lac du parc Georges-Valbon (La Courneuve) : aucun tronçon BD TOPO.
        $values['measure_form']['locations'][0]['wholeCity']['exceptions'][0]['zone']['geometry'] = '{"type":"Polygon","coordinates":[[[2.4013,48.943],[2.4027,48.943],[2.4027,48.944],[2.4013,48.944],[2.4013,48.943]]]}';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        // Une zone d'exception sans rue ne soustrairait rien : refus visible, comme au niveau localisation.
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(
            'Aucune rue n\'a été trouvée à l\'intérieur de la zone dessinée.',
            $crawler->filter('#measure_form_locations_0_wholeCity_exceptions_0_zone_geometry_error')->text(),
        );
    }

    public function testAddZone(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['zone']['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['zone']['label'] = 'Quartier de la Rue Ardoin';
        // Périmètre autour de la Rue Ardoin à Saint-Ouen-sur-Seine (93070)
        $values['measure_form']['locations'][0]['zone']['geometry'] = '{"type":"Polygon","coordinates":[[[2.325,48.9125],[2.331,48.9125],[2.331,48.9152],[2.325,48.9152],[2.325,48.9125]]]}';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $streams = $crawler->filter('turbo-stream')->extract(['action', 'target']);
        $this->assertContains(['append', 'measure_list'], $streams);
    }

    public function testAddZoneWithoutStreets(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $values['measure_form']['locations'][0]['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['zone']['roadType'] = 'zone';
        $values['measure_form']['locations'][0]['zone']['label'] = 'Zone sans rue';
        // Périmètre au milieu d'un lac du parc Georges-Valbon (La Courneuve) : dans le
        // périmètre de la Seine-Saint-Denis mais sans aucun tronçon de route BD TOPO.
        $values['measure_form']['locations'][0]['zone']['geometry'] = '{"type":"Polygon","coordinates":[[[2.4013,48.943],[2.4027,48.943],[2.4027,48.944],[2.4013,48.944],[2.4013,48.943]]]}';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Aucune rue n\'a été trouvée à l\'intérieur de la zone dessinée.', $crawler->filter('#measure_form_locations_0_zone_geometry_error')->text());
    }

    public function testLocationOutOfOrganization(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['heavyGoodsVehicle', 'dimensions', 'other'];
        $values['measure_form']['vehicleSet']['otherRestrictedTypeText'] = 'Matières dangereuses';
        $values['measure_form']['vehicleSet']['exemptedTypes'] = ['commercial', 'other'];
        $values['measure_form']['vehicleSet']['otherExemptedTypeText'] = 'Déchets industriels';
        $values['measure_form']['vehicleSet']['heavyweightMaxWeight'] = 3.5;
        $values['measure_form']['vehicleSet']['maxWidth'] = 0.0; // Zero OK
        $values['measure_form']['vehicleSet']['maxLength'] = -0; // Zero OK
        $values['measure_form']['vehicleSet']['maxHeight'] = '2.50';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'certainDays';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['dailyRange']['applicableDays'] = ['monday'];
        $values['measure_form']['periods'][0]['timeSlots'][0]['startTime']['hour'] = '8';
        $values['measure_form']['periods'][0]['timeSlots'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['timeSlots'][0]['endTime']['hour'] = '20';
        $values['measure_form']['periods'][0]['timeSlots'][0]['endTime']['minute'] = '0';

        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '44195_0137';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        unset($values['measure_form']['locations'][0]['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromHouseNumber'] = '15';
        $values['measure_form']['locations'][0]['namedStreet']['toHouseNumber'] = '37bis';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith('L\'organisation "Département de Seine-Saint-Denis" ne semble pas avoir les compétences pour intervenir sur ce linéaire de route. S\'il s\'agit d\'une erreur, vous pouvez contacter le support DiaLog.', $crawler->filter('#measure_form_locations_0_roadType_error')->text());
    }

    public function testGeocodingFailureFullRoad(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['isEntireStreet'] = '1';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '59368';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'La Madeleine (59110)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '12345_6789';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Rue inconnue';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith('Cette adresse n’est pas reconnue. Vérifier le nom de la voie, et les numéros de début et fin.', $crawler->filter('#measure_form_locations_0_namedStreet_roadName_error')->text());
    }

    public function testAddLaneWithBlankHouseNumbers(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '44195_0137';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        unset($values['measure_form']['locations'][0]['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromPointType'] = 'houseNumber';
        $values['measure_form']['locations'][0]['namedStreet']['fromHouseNumber'] = '';
        $values['measure_form']['locations'][0]['namedStreet']['toPointType'] = 'houseNumber';
        $values['measure_form']['locations'][0]['namedStreet']['toHouseNumber'] = '';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_namedStreet_fromHouseNumber_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_namedStreet_toHouseNumber_error')->text());
    }

    public function testAddLaneWithBlankFromRoadName(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '44195_0137';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        unset($values['measure_form']['locations'][0]['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromPointType'] = 'intersection';
        $values['measure_form']['locations'][0]['namedStreet']['fromRoadName'] = '';
        $values['measure_form']['locations'][0]['namedStreet']['toPointType'] = 'houseNumber';
        $values['measure_form']['locations'][0]['namedStreet']['toRoadName'] = '15';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '0';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-31';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '23';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '59';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Veuillez choisir une voie parmi la liste. Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_namedStreet_fromRoadName_error')->text());
    }

    public function testAddLaneWithBlankToRoadName(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '44195_0137';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        unset($values['measure_form']['locations'][0]['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromPointType'] = 'houseNumber';
        $values['measure_form']['locations'][0]['namedStreet']['fromRoadName'] = '15';
        $values['measure_form']['locations'][0]['namedStreet']['toPointType'] = 'intersection';
        $values['measure_form']['locations'][0]['namedStreet']['toRoadName'] = '';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '0';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-31';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '23';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '59';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Veuillez choisir une voie parmi la liste. Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_namedStreet_toRoadName_error')->text());
    }

    public function testAddLaneWithUnknownHouseNumbers(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '44195_0137';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        unset($values['measure_form']['locations'][0]['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromHouseNumber'] = '15';
        $values['measure_form']['locations'][0]['namedStreet']['toHouseNumber'] = '999'; // Mock will return no result
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith('La géolocalisation de la voie entre ces points a échoué', $crawler->filter('#measure_form_locations_0_namedStreet_fromPointType_error')->text());
    }

    public function testAddLaneWithGeocodingOutage(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = '44195_0137';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        unset($values['measure_form']['locations'][0]['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromHouseNumber'] = '503'; // Mock simulates an API Adresse outage
        $values['measure_form']['locations'][0]['namedStreet']['toHouseNumber'] = '37bis';
        $values['measure_form']['locations'][0]['namedStreet']['direction'] = DirectionEnum::BOTH->value;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith('Le service de géolocalisation est momentanément indisponible', $crawler->filter('#measure_form_locations_0_namedStreet_roadName_error')->text());
    }

    public static function provideTestAddNumberedRoad(): array
    {
        return [
            'departmentalRoad' => [
                'locationForm' => [
                    'roadType' => RoadTypeEnum::DEPARTMENTAL_ROAD->value,
                    RoadTypeEnum::DEPARTMENTAL_ROAD->value => [
                        'administrator' => 'Ardèche',
                        'roadNumber' => 'D906',
                        'fromPointNumber' => '34',
                        'fromSide' => 'U',
                        'fromAbscissa' => '100',
                        'toPointNumber' => '35',
                        'toSide' => 'U',
                        'toAbscissa' => '650',
                    ],
                ],
                'expectedText' => 'D906 (Ardèche) du PR 34+100 (côté U) au PR 35+650 (côté U)',
            ],
            'nationalRoad' => [
                'locationForm' => [
                    'roadType' => RoadTypeEnum::NATIONAL_ROAD->value,
                    RoadTypeEnum::NATIONAL_ROAD->value => [
                        'administrator' => 'DIR Ouest',
                        'roadNumber' => 'N176',
                        'fromPointNumber' => '1',
                        'fromSide' => 'D',
                        'fromAbscissa' => '0',
                        'toPointNumber' => '2',
                        'toSide' => 'D',
                        'toAbscissa' => '50',
                    ],
                ],
                'expectedText' => 'N176 (DIR Ouest) du PR 1+0 (côté D) au PR 2+50 (côté D)',
            ],
            // Rocade de Rennes : une boucle, impossible à décrire entre deux PR (#2237)
            'entireNationalRoad' => [
                'locationForm' => [
                    'roadType' => RoadTypeEnum::NATIONAL_ROAD->value,
                    RoadTypeEnum::NATIONAL_ROAD->value => [
                        'administrator' => 'DIR Ouest',
                        'roadNumber' => 'N136',
                        'isEntireRoad' => '1',
                    ],
                ],
                'expectedText' => 'N136 (DIR Ouest)',
            ],
            'entireDepartmentalRoad' => [
                'locationForm' => [
                    'roadType' => RoadTypeEnum::DEPARTMENTAL_ROAD->value,
                    RoadTypeEnum::DEPARTMENTAL_ROAD->value => [
                        'administrator' => 'Ardèche',
                        'roadNumber' => 'D906',
                        'isEntireRoad' => '1',
                        // Des PR déjà saisis avant de cocher la case ne sont pas retenus
                        'fromPointNumber' => '34',
                        'fromSide' => 'U',
                        'toPointNumber' => '35',
                        'toSide' => 'U',
                        'direction' => DirectionEnum::A_TO_B->value,
                    ],
                ],
                'expectedText' => 'D906 (Ardèche)',
            ],
        ];
    }

    #[DataProvider('provideTestAddNumberedRoad')]
    public function testAddNumberedRoad(array $locationForm, string $expectedText): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_WINTER_MAINTENANCE . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0] = $locationForm;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['endDate'] = '2023-11-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $measures = $crawler->filter('[data-testid="measure"]');

        $this->assertSame('Circulation interdite', $measures->eq(0)->filter('h3')->text());
        $this->assertSame($expectedText, $measures->eq(0)->filter('.app-card__content li')->eq(3)->text());
    }

    public function testAddNumberedRoadWithoutReferencePointsIsRefusedUnlessEntireRoad(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_WINTER_MAINTENANCE . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        // La case « Route entière » est proposée, décochée, et les PR restent saisissables
        $checkbox = $crawler->filter('#measure_form_locations_0_nationalRoad_isEntireRoad');
        $this->assertCount(1, $checkbox);
        $this->assertNull($checkbox->attr('checked'));
        $this->assertStringStartsWith('Route entière', $crawler->filter('label[for="measure_form_locations_0_nationalRoad_isEntireRoad"]')->text());
        $pointsFieldset = $crawler->filter('fieldset[aria-label="Points de repère de début et de fin"]')->eq(0);
        $this->assertNull($pointsFieldset->attr('hidden'));
        $this->assertNull($pointsFieldset->attr('disabled'));

        $form = $crawler->selectButton('Valider')->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0] = [
            'roadType' => RoadTypeEnum::NATIONAL_ROAD->value,
            RoadTypeEnum::NATIONAL_ROAD->value => [
                'administrator' => 'DIR Ouest',
                'roadNumber' => 'N136',
            ],
        ];
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['endDate'] = '2023-11-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        // Sans PR et sans la case cochée, la route n'est pas prise en entier à l'insu de l'utilisateur
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Veuillez choisir un PR parmi la liste.', $crawler->filter('#measure_form_locations_0_nationalRoad_fromPointNumberWithDepartmentCodeLabel_error')->text());
        $this->assertSame('Veuillez choisir un PR parmi la liste.', $crawler->filter('#measure_form_locations_0_nationalRoad_toPointNumberWithDepartmentCodeLabel_error')->text());
    }

    public function testAddNumberedRoadWinterMaintenance(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_WINTER_MAINTENANCE . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0] = [
            'roadType' => RoadTypeEnum::NATIONAL_ROAD->value,
            RoadTypeEnum::NATIONAL_ROAD->value => [
                'administrator' => 'DIR Ouest',
                'roadNumber' => 'N176',
                'fromPointNumber' => '24',
                'fromSide' => 'D',
                'fromAbscissa' => '0',
                'toPointNumber' => '28',
                'toSide' => 'D',
                'toAbscissa' => '0',
                'storageArea' => StorageAreaFixture::UUID_DIRO_N176,
            ],
        ];
        $values['measure_form']['periods'][0]['startDate'] = '2025-01-15';
        $values['measure_form']['periods'][0]['endDate'] = '2025-01-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $measures = $crawler->filter('[data-testid="measure"]');

        $this->assertSame('Circulation interdite', $measures->eq(0)->filter('h3')->text());
        $this->assertSame(
            'N176 (DIR Ouest) du PR 24+0 (côté D) au PR 28+0 (côté D) Aire de stockage : Zone de stockage 18-22 N176 Voie de droite',
            $measures->eq(0)->filter('.app-card__content li')->eq(3)->text(),
        );
    }

    public function testAddDepartmentalRoadWithUnknownPointNumbers(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['departmentalRoad']['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['departmentalRoad']['administrator'] = 'Ardèche';
        $values['measure_form']['locations'][0]['departmentalRoad']['roadNumber'] = 'D110';
        $values['measure_form']['locations'][0]['departmentalRoad']['fromPointNumber'] = '6';
        $values['measure_form']['locations'][0]['departmentalRoad']['toPointNumber'] = '15';
        $values['measure_form']['locations'][0]['departmentalRoad']['fromSide'] = 'D';
        $values['measure_form']['locations'][0]['departmentalRoad']['toSide'] = 'D';
        $values['measure_form']['locations'][0]['departmentalRoad']['fromAbscissa'] = 100;
        $values['measure_form']['locations'][0]['departmentalRoad']['toAbscissa'] = 650;
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith('La géolocalisation de la route entre ces points de repère a échoué', $crawler->filter('#measure_form_locations_0_departmentalRoad_roadNumber_error')->text());
    }

    public function testAddRawGeoJSONAsUserShown(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_RAWGEOJSON . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $roadTypeOptions = $crawler->filter('#measure_form_locations_0_roadType')->filter('option');
        $this->assertSame('Tracé de linéaire (voie)', $roadTypeOptions->eq(4)->innerText());
        $this->assertSame(null, $roadTypeOptions->eq(4)->attr('hidden'));
        $this->assertSame(null, $roadTypeOptions->eq(4)->attr('disabled'));

        // La carte de dessin est zoomée sur l'organisation, et l'état "Modifier le tracé"
        // n'est pas proposé tant que la localisation n'a pas été enregistrée
        $drawMap = $crawler->filter('[data-controller="draw-line-map"]')->first();
        $bbox = json_decode($drawMap->attr('data-draw-line-map-org-bbox-json-value'), true);
        $this->assertCount(4, $bbox);
        $this->assertSame('false', $drawMap->attr('data-draw-line-map-persisted-value'));
    }

    public function testOrganizationPerimeterForDrawMaps(): void
    {
        $client = $this->login();

        // Organisation dotée d'un contour administratif : il est fourni aux cartes de dessin
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_RAWGEOJSON . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $perimeter = json_decode($crawler->filter('[data-testid="measure"]')->attr('data-organization-perimeter'), true);
        $this->assertSame('Polygon', $perimeter['type']);
        $this->assertNotEmpty($perimeter['coordinates']);

        // Organisation sans contour (DiaLog) : aucun contour à afficher
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_WINTER_MAINTENANCE . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertNull($crawler->filter('[data-testid="measure"]')->attr('data-organization-perimeter'));
    }

    public function testAddRawGeoJSONAsAdmin(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_RAWGEOJSON . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'rawGeoJSON';
        $values['measure_form']['locations'][0]['rawGeoJSON']['label'] = 'Village olympique';
        $values['measure_form']['locations'][0]['rawGeoJSON']['geometry'] = '{"type": "Point", "coordinates": [2.3305975477333334, 48.91891596499872]}';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '0';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-31';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '23';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '59';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $measures = $crawler->filter('[data-testid="measure"]');

        $this->assertSame('Circulation interdite', $measures->eq(0)->filter('h3')->text());
        $this->assertSame('Village olympique - tracé de linéaire (voie)', $measures->eq(0)->filter('.app-card__content li')->eq(3)->text());
    }

    public function testAddRawGeoJSONWithExceptionAsAdmin(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_RAWGEOJSON . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'rawGeoJSON';
        $values['measure_form']['locations'][0]['rawGeoJSON']['label'] = 'Village olympique';
        $values['measure_form']['locations'][0]['rawGeoJSON']['geometry'] = '{"type": "LineString", "coordinates": [[2.3295, 48.9184], [2.3315, 48.9194]]}';
        // Un tronçon du tracé est exclu de la restriction (exception de type tracé libre)
        $values['measure_form']['locations'][0]['rawGeoJSON']['exceptions'][0]['roadType'] = 'rawGeoJSON';
        $values['measure_form']['locations'][0]['rawGeoJSON']['exceptions'][0]['rawGeoJSON']['label'] = 'Passage réservé';
        $values['measure_form']['locations'][0]['rawGeoJSON']['exceptions'][0]['rawGeoJSON']['geometry'] = '{"type": "LineString", "coordinates": [[2.3304, 48.9188], [2.3308, 48.9190]]}';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '0';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-31';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '23';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '59';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(200);

        $measures = $crawler->filter('[data-testid="measure"]');

        $this->assertSame('Circulation interdite', $measures->eq(0)->filter('h3')->text());

        // L'exception apparaît dans le résumé de la localisation
        $measureHtml = $measures->eq(0)->html();
        $this->assertStringContainsString('Sauf :', $measureHtml);
        $this->assertStringContainsString('Passage réservé', $measureHtml);
    }

    public function testAddRawGeoJSONAsAdminInvalidBlank(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_RAWGEOJSON . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'rawGeoJSON';
        $values['measure_form']['locations'][0]['rawGeoJSON']['label'] = '';
        $values['measure_form']['locations'][0]['rawGeoJSON']['geometry'] = '';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_rawGeoJSON_label_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_locations_0_rawGeoJSON_geometry_error')->text());
    }

    public function testAddRawGeoJSONAsAdminInvalidGeometryJSON(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_RAWGEOJSON . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['locations'][0]['roadType'] = 'rawGeoJSON';
        $values['measure_form']['locations'][0]['rawGeoJSON']['label'] = 'Test';
        $values['measure_form']['locations'][0]['rawGeoJSON']['geometry'] = '{notvalidjson'; // Trigger invalid JSON error

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringStartsWith('Cette valeur doit être une géométrie GeoJSON valide', $crawler->filter('#measure_form_locations_0_rawGeoJSON_geometry_error')->text());
    }

    public function testInvalidVehicleSetBlankRestrictedTypes(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $this->assertStringContainsString('Veuillez spécifier un ou plusieurs véhicules concernés.', $crawler->filter('#measure_form_vehicleSet_restrictedTypes_error')->text());
    }

    public function testInvalidVehicleSetBlankHeavyweightMaxWeight(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['heavyGoodsVehicle'];

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_vehicleSet_heavyweightMaxWeight_error')->text());
    }

    public function testInvalidVehicleSetBlankOtherRestrictedTypeText(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['other'];
        $values['measure_form']['vehicleSet']['otherRestrictedTypeText'] = '';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_vehicleSet_otherRestrictedTypeText_error')->text());
    }

    public function testInvalidVehicleSetBlankOtherExemptedTypeText(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['vehicleSet']['exemptedTypes'] = ['other'];
        $values['measure_form']['vehicleSet']['otherExemptedTypeText'] = '';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_vehicleSet_otherExemptedTypeText_error')->text());
    }

    public function testInvalidBlankCritairTypes(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . $this->createZfeRegulation($client) . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['critair'];
        $values['measure_form']['vehicleSet']['critairTypes'] = [];

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_vehicleSet_critairTypes_error')->text());
    }

    public function testHeavyweightMaxWeightChoices(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $choices = $crawler
            ->filter('select[name="measure_form[vehicleSet][heavyweightMaxWeight]"] > option')
            ->each(fn ($node) => [$node->attr('value'), $node->text()]);

        $this->assertEquals([
            ['', 'Sélectionner le poids'],
            ['3.5', 3.5],
            ['7.5', 7.5],
            ['12', 12],
            ['15', 15],
            ['19', 19],
            ['26', 26],
            ['32', 32],
            ['44', 44],
        ], $choices);
    }

    public function testInvalidCritairTypes(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . $this->createZfeRegulation($client) . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['critair'];
        $values['measure_form']['vehicleSet']['critairTypes'] = ['invalidCritair'];

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_vehicleSet_critairTypes_error')->text());
    }

    public function testInvalidVehicleSetOtherTextsTooLong(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['other'];
        $values['measure_form']['vehicleSet']['otherRestrictedTypeText'] = str_repeat('a', 101);
        $values['measure_form']['vehicleSet']['exemptedTypes'] = ['other'];
        $values['measure_form']['vehicleSet']['otherExemptedTypeText'] = str_repeat('a', 301);

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette chaîne est trop longue. Elle doit contenir au maximum 100 caractères.', $crawler->filter('#measure_form_vehicleSet_otherRestrictedTypeText_error')->text());
        $this->assertStringContainsString('Cette chaîne est trop longue. Elle doit contenir au maximum 300 caractères.', $crawler->filter('#measure_form_vehicleSet_otherExemptedTypeText_error')->text());
    }

    public function testInvalidVehicleSetBlankDimensions(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['dimensions'];

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Veuillez spécifier le gabarit des véhicules concernés.', $crawler->filter('#measure_form_vehicleSet_restrictedTypes_error')->text());
    }

    public function testInvalidVehicleSetCharacteristicsNotNumber(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/4ce75a1f-82f3-40ee-8f95-48d0f04446aa/measure/add'); // Has no measure yet
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['dimensions'];
        $values['measure_form']['vehicleSet']['maxWidth'] = 'true';
        $values['measure_form']['vehicleSet']['maxLength'] = [12];
        $values['measure_form']['vehicleSet']['maxHeight'] = '2.4m';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette valeur n\'est pas un nombre valide.', $crawler->filter('#measure_form_vehicleSet_maxWidth_error')->text());
        $this->assertStringContainsString('Cette valeur n\'est pas un nombre valide.', $crawler->filter('#measure_form_vehicleSet_maxLength_error')->text());
        $this->assertStringContainsString('Cette valeur n\'est pas un nombre valide.', $crawler->filter('#measure_form_vehicleSet_maxHeight_error')->text());
    }

    public function testInvalidVehicleSetCharacteristicsNotPositive(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();
        $values = $form->getPhpValues();
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'no';
        $values['measure_form']['vehicleSet']['restrictedTypes'] = ['dimensions'];
        $values['measure_form']['vehicleSet']['maxWidth'] = -0.1;
        $values['measure_form']['vehicleSet']['maxLength'] = -2.3;
        $values['measure_form']['vehicleSet']['maxHeight'] = -12;

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Cette valeur doit être supérieure ou égale à zéro.', $crawler->filter('#measure_form_vehicleSet_maxWidth_error')->text());
        $this->assertStringContainsString('Cette valeur doit être supérieure ou égale à zéro.', $crawler->filter('#measure_form_vehicleSet_maxLength_error')->text());
        $this->assertStringContainsString('Cette valeur doit être supérieure ou égale à zéro.', $crawler->filter('#measure_form_vehicleSet_maxHeight_error')->text());
    }

    public function testPermanentInvalidBlankPeriod(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_PERMANENT . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['roadName'] = 'Route du Grand Brossais';
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '1';
        $values['measure_form']['periods'][0]['recurrenceType'] = '';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '';
        $values['measure_form']['periods'][0]['startDate'] = '';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_periods_0_startDate_error')->text());
    }

    public function testTemporaryInvalidBlankPeriod(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = 'Route du Grand Brossais';
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['isPermanent'] = '0';
        $values['measure_form']['periods'][0]['recurrenceType'] = '';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '';
        $values['measure_form']['periods'][0]['startDate'] = '';
        $values['measure_form']['periods'][0]['endDate'] = '';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_periods_0_startTime_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_periods_0_endTime_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_periods_0_startDate_error')->text());
        $this->assertSame('Cette valeur ne doit pas être vide.', $crawler->filter('#measure_form_periods_0_endDate_error')->text());
    }

    public function testInvalidPeriod(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSecurityHeaders();

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Bad period
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['cityCode'] = '44195';
        $values['measure_form']['locations'][0]['cityLabel'] = 'Savenay (44260)';
        $values['measure_form']['locations'][0]['roadName'] = 'Route du Grand Brossais';
        $values['measure_form']['type'] = 'noEntry';
        $values['measure_form']['vehicleSet']['allVehicles'] = 'yes';
        $values['measure_form']['periods'][0]['recurrenceType'] = 'everyDay';
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-30';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '10';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-29';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '8';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '0';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('La date de fin doit être supérieure à la date de début.', $crawler->filter('#measure_form_periods_0_endDate_error')->text());

        // Bad period time
        $values['measure_form']['periods'][0]['startDate'] = '2023-10-29';
        $values['measure_form']['periods'][0]['startTime']['hour'] = '10';
        $values['measure_form']['periods'][0]['startTime']['minute'] = '0';
        $values['measure_form']['periods'][0]['endDate'] = '2023-10-29';
        $values['measure_form']['periods'][0]['endTime']['hour'] = '8';
        $values['measure_form']['periods'][0]['endTime']['minute'] = '0';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('L\'heure de fin doit être supérieure à l\'heure de début.', $crawler->filter('#measure_form_periods_0_endTime_error')->text());

        // Bad values
        $values['measure_form']['periods'][0]['recurrenceType'] = 'test';
        $values['measure_form']['periods'][0]['startDate'] = 'test';
        $values['measure_form']['periods'][0]['startTime']['hour'] = 'test';
        $values['measure_form']['periods'][0]['startTime']['minute'] = 'test';
        $values['measure_form']['periods'][0]['endDate'] = 'test';
        $values['measure_form']['periods'][0]['endTime']['hour'] = 'test';
        $values['measure_form']['periods'][0]['endTime']['minute'] = 'test';
        $values['measure_form']['periods'][0]['dailyRange']['applicableDays'] = 'test';
        $values['measure_form']['periods'][0]['timeSlots'][0]['startTime']['hour'] = 'test';
        $values['measure_form']['periods'][0]['timeSlots'][0]['startTime']['minute'] = 'test';
        $values['measure_form']['periods'][0]['timeSlots'][0]['endTime']['hour'] = 'test';
        $values['measure_form']['periods'][0]['timeSlots'][0]['endTime']['minute'] = 'test';

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_periods_0_dailyRange_applicableDays_error')->text());
        $this->assertStringContainsString('Cette valeur n\'est pas une heure valide.', $crawler->filter('#measure_form_periods_0_timeSlots_0_startTime_error')->text());
        $this->assertStringContainsString('Cette valeur n\'est pas une heure valide.', $crawler->filter('#measure_form_periods_0_timeSlots_0_endTime_error')->text());
        $this->assertSame('Le choix sélectionné est invalide.', $crawler->filter('#measure_form_periods_0_recurrenceType_error')->text());
        $this->assertStringContainsString('Cette valeur n\'est pas une heure valide.', $crawler->filter('#measure_form_periods_0_startTime_error')->text());
        $this->assertStringContainsString('Cette valeur n\'est pas une heure valide.', $crawler->filter('#measure_form_periods_0_endTime_error')->text());
        $this->assertSame('Cette valeur n\'est pas une date valide.', $crawler->filter('#measure_form_periods_0_endDate_error')->text());
        $this->assertSame('Cette valeur n\'est pas une date valide.', $crawler->filter('#measure_form_periods_0_startDate_error')->text());
    }

    public function testRegulationOrderRecordNotFound(): void
    {
        $client = $this->login();
        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_DOES_NOT_EXIST . '/measure/add');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testBadUuid(): void
    {
        $client = $this->login();
        $client->request('GET', '/_fragment/regulations/aaaaaaaa/measure/add');

        $this->assertResponseStatusCodeSame(400);
    }

    public function testCancel(): void
    {
        $client = $this->login();
        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $client->clickLink('Annuler');
        $this->assertResponseStatusCodeSame(200);
        $this->assertRouteSame('fragment_regulation_measure_add_link', ['regulationOrderRecordUuid' => RegulationOrderRecordFixture::UUID_TYPICAL]);
    }

    public function testFieldsTooLong(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['roadType'] = 'lane';
        $values['measure_form']['locations'][0]['namedStreet']['cityCode'] = str_repeat('a', 6);
        $values['measure_form']['locations'][0]['namedStreet']['cityLabel'] = str_repeat('a', 256);
        $values['measure_form']['locations'][0]['namedStreet']['roadBanId'] = str_repeat('a', 21);
        $values['measure_form']['locations'][0]['namedStreet']['roadName'] = str_repeat('a', 256);
        unset($values['location_form']['namedStreet']['isEntireStreet']);
        $values['measure_form']['locations'][0]['namedStreet']['fromHouseNumber'] = str_repeat('a', 9);
        $values['measure_form']['locations'][0]['namedStreet']['fromRoadBanId'] = str_repeat('a', 21);
        $values['measure_form']['locations'][0]['namedStreet']['fromRoadName'] = str_repeat('a', 256);
        $values['measure_form']['locations'][0]['namedStreet']['toHouseNumber'] = str_repeat('a', 9);
        $values['measure_form']['locations'][0]['namedStreet']['toRoadBanId'] = str_repeat('a', 21);
        $values['measure_form']['locations'][0]['namedStreet']['toRoadName'] = str_repeat('a', 256);

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette chaîne doit contenir exactement 5 caractères. Cette chaîne est trop longue. Elle doit contenir au maximum 255 caractères.', $crawler->filter('#measure_form_locations_0_namedStreet_cityLabel_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 20 caractères. Cette chaîne est trop longue. Elle doit contenir au maximum 255 caractères.', $crawler->filter('#measure_form_locations_0_namedStreet_roadName_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 8 caractères.', $crawler->filter('#measure_form_locations_0_namedStreet_fromHouseNumber_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 20 caractères. Cette chaîne est trop longue. Elle doit contenir au maximum 255 caractères.', $crawler->filter('#measure_form_locations_0_namedStreet_fromRoadName_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 8 caractères.', $crawler->filter('#measure_form_locations_0_namedStreet_toHouseNumber_error')->text());
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 20 caractères. Cette chaîne est trop longue. Elle doit contenir au maximum 255 caractères.', $crawler->filter('#measure_form_locations_0_namedStreet_toRoadName_error')->text());
    }

    public function testFieldsTooLongDepartmentalRoad(): void
    {
        $client = $this->login();
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');

        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['roadType'] = 'departmentalRoad';
        $values['measure_form']['locations'][0]['departmentalRoad']['administrator'] = 'Ain';
        $values['measure_form']['locations'][0]['departmentalRoad']['roadNumber'] = str_repeat('a', 51);

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 50 caractères.', $crawler->filter('#measure_form_locations_0_departmentalRoad_roadNumber_error')->text());
    }

    public function testFieldsTooLongRawGeoJSON(): void
    {
        $client = $this->login(UserFixture::DEPARTMENT_93_ADMIN_EMAIL);
        $crawler = $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');

        $this->assertResponseStatusCodeSame(200);

        $saveButton = $crawler->selectButton('Valider');
        $form = $saveButton->form();

        // Get the raw values.
        $values = $form->getPhpValues();
        $values['measure_form']['locations'][0]['roadType'] = 'rawGeoJSON';
        $values['measure_form']['locations'][0]['rawGeoJSON']['geometry'] = 'geom';
        $values['measure_form']['locations'][0]['rawGeoJSON']['label'] = str_repeat('a', 5001);

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values, $form->getPhpFiles());

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cette chaîne est trop longue. Elle doit contenir au maximum 5000 caractères.', $crawler->filter('#measure_form_locations_0_rawGeoJSON_label_error')->text());
    }

    public function testCannotAccessBecauseDifferentOrganization(): void
    {
        $client = $this->login(UserFixture::OTHER_ORG_USER_EMAIL);
        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testWithoutAuthenticatedUser(): void
    {
        $client = static::createClient();
        $client->request('GET', '/_fragment/regulations/' . RegulationOrderRecordFixture::UUID_TYPICAL . '/measure/add');
        $this->assertResponseRedirects('http://localhost/login', 302);
    }
}
