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
use Symfony\Component\Routing\RouterInterface;

final class MapDataController
{
    public function __construct(
        private FormFactoryInterface $formFactory,
        private RouterInterface $router,
        private LocationRepositoryInterface $locationRepository,
        private DateUtilsInterface $dateUtils,
    ) {
    }

    #[Route(
        '/carte/data.geojson',
        name: 'app_carto_data',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $dto = new MapFilterDTO($this->dateUtils->getNow());
        $form = $this->formFactory->create(
            type: MapFilterFormType::class,
            data: $dto,
            options: [
                'action' => $this->router->generate('app_carto_data'),
                'method' => 'GET',
                'attr' => [
                    'data-turbo-action' => 'replace',
                ],
            ],
        );
        $form->handleRequest($request);

        $locationsAsGeoJson = $this->locationRepository->findAllForMapAsGeoJSON(
            $dto->displayPermanentRegulations,
            $dto->displayTemporaryRegulations,
            $dto->measureTypes,
            $dto->startDate,
            $dto->endDate,
            includeHeavyGoodsVehicles: $dto->displayHeavyGoodsVehicles,
            collectivity: CollectivityIdentifier::tryFromParameters($request->query->getString('collectivityType'), $request->query->getString('collectivityCode')),
        );

        return new Response(
            $locationsAsGeoJson,
            headers: [
                'Content-Type' => 'application/json',
            ],
        );
    }
}
