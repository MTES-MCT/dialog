<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller\Map;

use App\Application\DateUtilsInterface;
use App\Application\RoadGeocoderInterface;
use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;
use App\Domain\Regulation\Repository\LocationRepositoryInterface;
use App\Domain\User\Repository\OrganizationRepositoryInterface;
use App\Infrastructure\Controller\DTO\MapFilterDTO;
use App\Infrastructure\Form\Map\MapFilterFormType;
use App\Infrastructure\Security\User\AbstractAuthenticatedUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class MapController
{
    public function __construct(
        private \Twig\Environment $twig,
        private FormFactoryInterface $formFactory,
        private DateUtilsInterface $dateUtils,
        private Security $security,
        private OrganizationRepositoryInterface $organizationRepository,
        private LocationRepositoryInterface $locationRepository,
        private RoadGeocoderInterface $roadGeocoder,
        private CollectivityRepositoryInterface $collectivityRepository,
    ) {
    }

    #[Route(
        '/carte',
        name: 'app_carto',
        methods: ['GET'],
    )]
    public function __invoke(
        Request $request,
        #[MapQueryParameter] ?Uuid $organizationUuid,
        #[MapQueryParameter] ?Uuid $regulationOrderRecordUuid,
        #[MapQueryParameter] ?string $insee,
        #[MapQueryParameter] ?string $collectivityType,
        #[MapQueryParameter] ?string $collectivityCode,
    ): Response {
        // Une collectivité mal formée ou inconnue est ignorée, comme un code INSEE mal formé.
        $collectivity = CollectivityIdentifier::tryFromParameters($collectivityType, $collectivityCode);
        $collectivityName = $collectivity !== null ? $this->collectivityRepository->findName($collectivity) : null;
        if ($collectivityName === null) {
            $collectivity = null;
        }

        $dto = new MapFilterDTO($this->dateUtils->getNow());

        // The URL template contains literal `{z}/{x}/{y}` placeholders (with curly braces)
        // expanded by MapLibre on the client side. Symfony's URL generator does not allow
        // emitting parameters that don't match the route requirements (digits), so we build
        // the URL template manually.
        $tilesUrl = '/carte/tiles/{z}/{x}/{y}.mvt';

        // Le filtre par collectivité ne fait pas partie du formulaire de filtres : il est transmis
        // aux tuiles (et aux brouillons, dont l'URL reprend celle des tuiles) via l'URL d'action.
        if ($collectivity !== null) {
            $tilesUrl .= '?' . http_build_query([
                'collectivityType' => $collectivity->type->value,
                'collectivityCode' => $collectivity->code,
            ]);
        }

        $form = $this->formFactory->create(
            type: MapFilterFormType::class,
            data: $dto,
            options: [
                'action' => $tilesUrl,
                'method' => 'GET',
                'csrf_protection' => false,
            ],
        );

        // Date de début par défaut (aujourd'hui), telle qu'elle apparaît dans l'URL de la carte.
        $defaultStartDate = $form->get('startDate')->getViewData();

        $submittedParams = $request->query->all($form->getName());
        if ($submittedParams !== [] && !\array_key_exists('statusFilterActive', $submittedParams)) {
            $submittedParams['displayPublished'] = 'yes';
            $submittedParams['statusFilterActive'] = '1';
            $request->query->set($form->getName(), $submittedParams);
        }

        // Un lien (partage, intégration dans un site tiers) créé avant le filtre « Zones » ne le
        // mentionne pas : les ZFE y restent affichées, comme elles l'étaient sous forme de tracés.
        if ($submittedParams !== [] && !\array_key_exists('zonesFilterActive', $submittedParams)) {
            $submittedParams['displayZfe'] = 'yes';
            $submittedParams['zonesFilterActive'] = '1';
            $request->query->set($form->getName(), $submittedParams);
        }

        // Le code d'intégration ne fige pas la date de début par défaut : en mode intégré, une date de
        // début absente signifie « à partir d'aujourd'hui » (une date volontairement vidée est transmise vide).
        // Sans cela, la carte intégrée dans un site tiers resterait bloquée au jour où le code a été copié.
        if ($submittedParams !== [] && $request->query->get('embed') && !\array_key_exists('startDate', $submittedParams)) {
            $submittedParams['startDate'] = $defaultStartDate;
            $request->query->set($form->getName(), $submittedParams);
        }

        $form->handleRequest($request);

        $user = $this->security->getUser();
        $userUuid = $user instanceof AbstractAuthenticatedUser ? $user->getUuid() : null;

        $cityCode = self::normalizeInseeCode($insee);

        // Du plus précis au plus général : un arrêté, puis une collectivité, puis une commune, puis une organisation.
        $initialBbox = match (true) {
            $regulationOrderRecordUuid !== null => $this->locationRepository->findMapBboxByRegulationOrderRecordUuid($regulationOrderRecordUuid->toString()),
            $collectivity !== null => $this->collectivityRepository->findMapBbox($collectivity),
            $cityCode !== null => $this->roadGeocoder->findCityBbox($cityCode),
            $organizationUuid !== null => $this->organizationRepository->findMapBboxByOrganizationUuid($organizationUuid->toString()),
            default => $this->organizationRepository->findInitialMapBbox($userUuid),
        };

        return new Response(
            $this->twig->render(
                name: 'map/map.html.twig',
                context: [
                    'form' => $form->createView(),
                    'tilesUrlTemplate' => $tilesUrl,
                    'initialBbox' => $initialBbox,
                    'defaultStartDate' => $defaultStartDate,
                    'cityCode' => $cityCode,
                    'collectivity' => $collectivity,
                    'collectivityName' => $collectivityName,
                ],
            ),
        );
    }

    /**
     * Code INSEE d'une commune : 5 chiffres, ou 2A/2B suivi de 3 chiffres pour la Corse.
     * Un code mal formé est ignoré : la carte s'affiche alors à sa position par défaut.
     */
    private static function normalizeInseeCode(?string $insee): ?string
    {
        if ($insee === null) {
            return null;
        }

        $insee = strtoupper(trim($insee));

        return preg_match('/^(\d{5}|2[AB]\d{3})$/', $insee) === 1 ? $insee : null;
    }
}
