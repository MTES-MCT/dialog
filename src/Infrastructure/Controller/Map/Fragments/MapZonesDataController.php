<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller\Map\Fragments;

use App\Application\DateUtilsInterface;
use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Regulation\Repository\LocationRepositoryInterface;
use App\Infrastructure\Controller\DTO\MapFilterDTO;
use App\Infrastructure\Form\Map\MapFilterFormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Périmètres des zones (ZFE) des arrêtés publiés, affichés sur la carte en polygones plutôt
 * qu'en tracés de rues. Les brouillons d'une organisation passent par MapDraftsDataController.
 */
final class MapZonesDataController
{
    public function __construct(
        private FormFactoryInterface $formFactory,
        private LocationRepositoryInterface $locationRepository,
        private DateUtilsInterface $dateUtils,
    ) {
    }

    #[Route(
        '/carte/zones.geojson',
        name: 'app_carto_zones_data',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $dto = new MapFilterDTO($this->dateUtils->getNow());
        $form = $this->formFactory->create(
            type: MapFilterFormType::class,
            data: $dto,
            options: [
                'method' => 'GET',
                'csrf_protection' => false,
            ],
        );
        $form->handleRequest($request);

        $zonesAsGeoJson = $dto->displayZfe
            ? $this->locationRepository->findZfeZonesForMapAsGeoJSON(
                $dto->displayPermanentRegulations,
                $dto->displayTemporaryRegulations,
                $dto->startDate,
                $dto->endDate,
                collectivity: CollectivityIdentifier::tryFromParameters($request->query->getString('collectivityType'), $request->query->getString('collectivityCode')),
            )
            : '{"type":"FeatureCollection","features":[]}';

        return new Response(
            $zonesAsGeoJson,
            headers: [
                'Content-Type' => 'application/json',
                // Données publiques, servies sans session comme les tuiles : mêmes règles de cache.
                'Cache-Control' => 'public, max-age=300, s-maxage=300, stale-while-revalidate=300',
            ],
        );
    }
}
