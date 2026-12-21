<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller\Regulation\Fragments;

use App\Application\CommandBusInterface;
use App\Application\QueryBusInterface;
use App\Application\Regulation\Command\SaveRegulationGeneralInfoCommand;
use App\Domain\Regulation\Specification\CanOrganizationAccessToRegulation;
use App\Infrastructure\Controller\Regulation\AbstractRegulationController;
use App\Infrastructure\Form\Regulation\WebsiteUrlFormType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Saisie du lien vers le site de la collectivité, propre aux arrêtés ZFE.
 */
final class SaveWebsiteUrlController extends AbstractRegulationController
{
    public function __construct(
        private \Twig\Environment $twig,
        private FormFactoryInterface $formFactory,
        private CommandBusInterface $commandBus,
        private RouterInterface $router,
        Security $security,
        CanOrganizationAccessToRegulation $canOrganizationAccessToRegulation,
        QueryBusInterface $queryBus,
    ) {
        parent::__construct($queryBus, $security, $canOrganizationAccessToRegulation);
    }

    #[Route(
        '/_fragment/regulations/{uuid}/website_url/form',
        name: 'fragment_regulations_website_url_form',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $uuid): Response
    {
        $regulationOrderRecord = $this->getRegulationOrderRecord($uuid);
        $this->denyAccessUnlessCanUpdate($regulationOrderRecord);

        if (!$regulationOrderRecord->getRegulationOrder()->isZfe()) {
            throw new NotFoundHttpException();
        }

        $command = SaveRegulationGeneralInfoCommand::create($regulationOrderRecord);
        $form = $this->formFactory->create(
            type: WebsiteUrlFormType::class,
            data: $command,
            options: [
                'action' => $this->router->generate('fragment_regulations_website_url_form', ['uuid' => $uuid]),
            ],
        );

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->commandBus->handle($command);
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return new Response(
                $this->twig->render(
                    name: 'regulation/fragments/_website_url.updated.stream.html.twig',
                    context: [
                        'uuid' => $uuid,
                        'websiteUrl' => $command->websiteUrl,
                        'regulationOrderRecord' => $regulationOrderRecord,
                    ],
                ),
            );
        }

        return new Response(
            $this->twig->render(
                name: 'regulation/fragments/_website_url_form.html.twig',
                context: [
                    'form' => $form->createView(),
                    'uuid' => $uuid,
                ],
            ),
            status: ($form->isSubmitted() && !$form->isValid())
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : Response::HTTP_OK,
        );
    }
}
