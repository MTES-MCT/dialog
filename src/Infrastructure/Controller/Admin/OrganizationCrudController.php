<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller\Admin;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\IdFactoryInterface;
use App\Application\Organization\Command\SyncOrganizationAdministrativeBoundariesCommand;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;
use App\Domain\Organization\Enum\OrganizationCodeTypeEnum;
use App\Domain\User\Organization;
use App\Domain\User\Repository\OrganizationRepositoryInterface;
use App\Infrastructure\Controller\Admin\Common\CommonAdminConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class OrganizationCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly IdFactoryInterface $idFactory,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly CommandBusInterface $commandBus,
        private readonly OrganizationRepositoryInterface $organizationRepository,
        private readonly CollectivityRepositoryInterface $collectivityRepository,
        private readonly DateUtilsInterface $dateUtils,
        private readonly CommonAdminConfiguration $commonAdminConfiguration,
    ) {
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Organisation')
            ->setEntityLabelInPlural('Organisations')
            ->setDefaultSort(['createdAt' => 'DESC'])
            // Affiche les champs qui correspondent au type d'organisation choisi
            ->setFormOptions(['attr' => ['data-controller' => 'value-toggle']])
        ;
    }

    public function configureFields(string $pageName): iterable
    {
        // Une DIR n'a ni code territorial ni département de rattachement : ces champs sont masqués pour elle
        $hiddenForDir = static fn (TextField $field): TextField => $field
            ->setFormTypeOption('row_attr.data-value-toggle-target', 'section')
            ->setFormTypeOption('row_attr.data-hidden-for', OrganizationCodeTypeEnum::DIR->value);

        $fields = [
            TextField::new('name')->setLabel('Nom de l\'organisation'),
            TextField::new('siret')->setLabel('Siret'),
            ChoiceField::new('codeType')
                ->setLabel('Type d\'organisation')
                ->setChoices([
                    'Commune' => OrganizationCodeTypeEnum::INSEE->value,
                    'EPCI' => OrganizationCodeTypeEnum::EPCI->value,
                    'Département' => OrganizationCodeTypeEnum::DEPARTMENT->value,
                    'Région' => OrganizationCodeTypeEnum::REGION->value,
                    'DIR' => OrganizationCodeTypeEnum::DIR->value,
                ])
                ->setFormTypeOption('attr.data-value-toggle-target', 'source')
                ->setFormTypeOption('attr.data-action', 'change->value-toggle#update')
                ->hideOnIndex(),
            $hiddenForDir(TextField::new('code'))->setLabel('Code territorial')->hideOnIndex(),
            ChoiceField::new('perimeterDepartmentCodes')
                ->setLabel('Départements du périmètre')
                ->setHelp('Le contour de la DIR est la réunion de ces départements. Il est recalculé à chaque enregistrement.')
                ->setChoices(Crud::PAGE_INDEX === $pageName ? [] : $this->getDepartmentChoices())
                ->allowMultipleChoices()
                ->setRequired(false)
                ->setFormTypeOption('row_attr.data-value-toggle-target', 'section')
                ->setFormTypeOption('row_attr.data-shown-for', OrganizationCodeTypeEnum::DIR->value)
                ->hideOnIndex(),
            TextField::new('codeWithType', 'Code territorial')->hideOnForm(),
            TextField::new('departmentCodeWithName')->setLabel('Département')->hideOnForm(),
            $hiddenForDir(TextField::new('departmentCode'))->setLabel('Code du département')->hideOnIndex(),
            $hiddenForDir(TextField::new('departmentName'))->setLabel('Nom du département')->hideOnIndex(),
            TextField::new('establishmentAddress', 'Adresse de l\'établissement')->setFormTypeOption('disabled', true)->hideOnForm(),
            AssociationField::new('establishment')->setLabel('Adresse de l\'établissement')->setFormTypeOption('disabled', true)->hideOnIndex(),
            DateTimeField::new('createdAt')->setLabel('Date de création')->hideOnForm(),
            DateTimeField::new('updatedAt')->setLabel('Date de mise à jour du contour')->hideOnForm(),
        ];

        return $fields;
    }

    public function createEntity(string $entityFqcn): Organization
    {
        return new Organization($this->idFactory->make());
    }

    public static function getEntityFqcn(): string
    {
        return Organization::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $syncAllGeometries = Action::new('syncAllGeometries', 'Mettre à jour les contours administratifs')
            ->linkToCrudAction('syncAllGeometries')
            ->setIcon('fa fa-sync')
            ->createAsGlobalAction();

        $showMap = Action::new('showMap', 'Voir la carte')
            ->linkToCrudAction('showMap')
            ->displayIf(static function (Organization $organization): bool {
                return null !== $organization->getGeometry();
            });

        $syncGeometrieForOrganization = Action::new('syncGeometrieForOrganization', 'Mettre à jour le contour admin.')
            ->linkToCrudAction('syncGeometrieForOrganization')
            ->displayIf(static function (Organization $organization): bool {
                return $organization->isDir()
                    ? [] !== $organization->getPerimeterDepartmentCodes()
                    : $organization->getSiret() && $organization->getCodeWithType() !== 'N/A';
            });

        $this->commonAdminConfiguration->configureCommonActions($actions);

        return $actions
            ->add(Crud::PAGE_INDEX, $syncAllGeometries)
            ->add(Crud::PAGE_INDEX, $showMap)
            ->add(Crud::PAGE_INDEX, $syncGeometrieForOrganization)
        ;
    }

    public function syncGeometrieForOrganization(AdminContext $context): RedirectResponse
    {
        $this->syncGeometry($context->getEntity()->getInstance());

        $fallbackUrl = $context->getReferrer()
            ?? $this->urlGenerator->generate('app_admin', [
                'crudAction' => 'index',
                'crudControllerFqcn' => self::class,
            ]);

        return $this->redirect($fallbackUrl);
    }

    public function syncAllGeometries(): RedirectResponse
    {
        $organizations = $this->organizationRepository->findAllEntities();
        foreach ($organizations as $organization) {
            $this->commandBus->dispatchAsync(new SyncOrganizationAdministrativeBoundariesCommand($organization->getUuid()));
        }

        $this->addFlash('success', 'La synchronisation des géométries a été lancée en arrière-plan. Cela peut prendre quelques minutes.');

        return $this->redirect($this->urlGenerator->generate('app_admin', [
            'crudAction' => 'index',
            'crudControllerFqcn' => self::class,
        ]));
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        parent::persistEntity($entityManager, $entityInstance);

        $this->syncDirGeometry($entityInstance);
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        parent::updateEntity($entityManager, $entityInstance);

        $this->syncDirGeometry($entityInstance);
    }

    public function showMap(): Response
    {
        $adminContext = $this->getContext();
        $organizationId = $adminContext->getRequest()->query->get('entityId');
        $organization = $this->organizationRepository->findOneByUuid($organizationId);

        if (!$organization || !$organization->getGeometry()) {
            $this->addFlash('danger', 'Organisation ou géométrie non trouvée.');

            return $this->redirect($this->urlGenerator->generate('app_admin', [
                'crudAction' => 'index',
                'crudControllerFqcn' => self::class,
            ]));
        }

        return $this->render('admin/organization/map.html.twig', [
            'organization' => $organization,
            'geometry' => $organization->getGeometry(),
        ]);
    }

    public function createNewFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $formBuilder = parent::createNewFormBuilder($entityDto, $formOptions, $context);
        $this->addPerimeterListener($formBuilder);

        $formBuilder->addEventListener(FormEvents::POST_SUBMIT, function ($event) {
            $form = $event->getForm();

            if (!$form->isValid()) {
                return;
            }

            /** @var Organization */
            $organization = $form->getData();

            $organization->setCreatedAt($this->dateUtils->getNow());
        });

        return $formBuilder;
    }

    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $formBuilder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $this->addPerimeterListener($formBuilder);

        return $formBuilder;
    }

    /**
     * La liste des départements ne vaut que pour une DIR, et une DIR n'a pas de contour sans elle.
     */
    private function addPerimeterListener(FormBuilderInterface $formBuilder): void
    {
        $formBuilder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $form = $event->getForm();

            /** @var Organization */
            $organization = $form->getData();

            if (!$organization->isDir()) {
                $organization->setPerimeterDepartmentCodes([]);
            } elseif (!$organization->getPerimeterDepartmentCodes()) {
                $form->get('perimeterDepartmentCodes')->addError(new FormError('Sélectionnez au moins un département : ils forment le contour de la DIR.'));
            }
        });
    }

    /**
     * Le contour d'une DIR est appliqué dès l'enregistrement : les contours des départements sont en base,
     * le calcul ne dépend d'aucun service externe.
     */
    private function syncDirGeometry(Organization $organization): void
    {
        if ($organization->isDir()) {
            $this->syncGeometry($organization);
        }
    }

    private function syncGeometry(Organization $organization): void
    {
        $isSynced = $this->commandBus->handle(new SyncOrganizationAdministrativeBoundariesCommand($organization->getUuid()));

        if ($isSynced) {
            $this->addFlash('success', 'La synchronisation de la géométrie a été effectuée avec succès.');

            return;
        }

        $this->addFlash('danger', $organization->isDir()
            ? \sprintf(
                'Aucun contour géographique n\'a pu être calculé pour les départements %s. Vérifiez que les contours des départements sont chargés (commande app:data:fr_collectivities).',
                implode(', ', $organization->getPerimeterDepartmentCodes()),
            )
            : \sprintf(
                'Aucun contour géographique n\'a pu être récupéré pour le code territorial %s. Vérifiez le code saisi.',
                $organization->getCodeWithType(),
            ));
    }

    /**
     * @return array<string, string> libellé => code du département
     */
    private function getDepartmentChoices(): array
    {
        $choices = [];

        foreach ($this->collectivityRepository->findAllByType(CollectivityTypeEnum::DEPARTEMENT) as $department) {
            $choices[\sprintf('%s (%s)', $department['name'], $department['code'])] = $department['code'];
        }

        return $choices;
    }
}
