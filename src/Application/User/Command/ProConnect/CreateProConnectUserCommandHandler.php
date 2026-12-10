<?php

declare(strict_types=1);

namespace App\Application\User\Command\ProConnect;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\IdFactoryInterface;
use App\Application\Organization\Command\GetOrCreateOrganizationBySiretCommand;
use App\Application\Organization\View\GetOrCreateOrganizationView;
use App\Domain\User\Enum\UserAccountStatusEnum;
use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\Exception\OrganizationFetchFailedException;
use App\Domain\User\Exception\OrganizationNotFoundException;
use App\Domain\User\OrganizationUser;
use App\Domain\User\ProConnectUser;
use App\Domain\User\Repository\OrganizationUserRepositoryInterface;
use App\Domain\User\Repository\ProConnectUserRepositoryInterface;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\Specification\IsUserAlreadyRegisteredInOrganization;
use App\Domain\User\User;

final class CreateProConnectUserCommandHandler
{
    public function __construct(
        private IdFactoryInterface $idFactory,
        private UserRepositoryInterface $userRepository,
        private ProConnectUserRepositoryInterface $proConnectUserRepository,
        private OrganizationUserRepositoryInterface $organizationUserRepository,
        private IsUserAlreadyRegisteredInOrganization $isUserAlreadyRegisteredInOrganization,
        private DateUtilsInterface $dateUtils,
        private CommandBusInterface $commandBus,
    ) {
    }

    public function __invoke(CreateProConnectUserCommand $command): void
    {
        $user = $this->userRepository->findOneByEmail($command->email);

        if ($user?->getProConnectUser()) {
            return;
        }

        if (!$user) {
            $user = (new User($this->idFactory->make()))
                ->setFullName(\sprintf('%s %s', $command->givenName, $command->usualName))
                ->setEmail($command->email)
                ->setRoles([UserRolesEnum::ROLE_USER->value])
                ->setRegistrationDate($this->dateUtils->getNow())
                ->setIsVerified()
                ->setAccountStatus(UserAccountStatusEnum::VALIDATED->value);

            $this->userRepository->add($user);
            $isMemberOfAnOrganization = false;
        } else {
            $isMemberOfAnOrganization = \count($this->organizationUserRepository->findByUserUuid($user->getUuid())) > 0;
        }

        try {
            $this->attachUserToOrganizationBySiret($user, $command->siret);
        } catch (OrganizationNotFoundException|OrganizationFetchFailedException $e) {
            // Un utilisateur déjà rattaché à une organisation (ex. une organisation sans SIRET)
            // peut se connecter même si le SIRET transmis par ProConnect n'est pas exploitable.
            if (!$isMemberOfAnOrganization) {
                throw $e;
            }
        }

        $proConnectUser = new ProConnectUser($this->idFactory->make(), $user);
        $user->setProConnectUser($proConnectUser);
        if ($user->getAccountStatus() !== UserAccountStatusEnum::REFUSED->value) {
            $user->setAccountStatus(UserAccountStatusEnum::VALIDATED->value);
        }
        $this->proConnectUserRepository->add($proConnectUser);
    }

    private function attachUserToOrganizationBySiret(User $user, string $siret): void
    {
        /** @var GetOrCreateOrganizationView $organizationView */
        $organizationView = $this->commandBus->handle(new GetOrCreateOrganizationBySiretCommand($siret));
        $organization = $organizationView->organization;

        if ($this->isUserAlreadyRegisteredInOrganization->isSatisfiedBy($user->getEmail(), $organization)) {
            return;
        }

        $organizationUser = (new OrganizationUser($this->idFactory->make()))
            ->setUser($user)
            ->setOrganization($organization)
            ->setIsOwner(!$organizationView->hasOrganizationUsers);
        $this->organizationUserRepository->add($organizationUser);
    }
}
