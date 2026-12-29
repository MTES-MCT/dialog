<?php

declare(strict_types=1);

namespace App\Application\User\Command;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\Exception\EmailSendingException;
use App\Application\IdFactoryInterface;
use App\Application\MailerInterface;
use App\Application\Organization\Command\GetOrCreateOrganizationBySiretCommand;
use App\Application\Organization\View\GetOrCreateOrganizationView;
use App\Application\PasswordHasherInterface;
use App\Application\StringUtilsInterface;
use App\Domain\Anct\Repository\TerritoryContactRepositoryInterface;
use App\Domain\Mail;
use App\Domain\User\Enum\UserAccountStatusEnum;
use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\Exception\UserAlreadyRegisteredException;
use App\Domain\User\OrganizationUser;
use App\Domain\User\PasswordUser;
use App\Domain\User\Repository\OrganizationUserRepositoryInterface;
use App\Domain\User\Repository\PasswordUserRepositoryInterface;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\User;

final class RegisterCommandHandler
{
    public function __construct(
        private IdFactoryInterface $idFactory,
        private UserRepositoryInterface $userRepository,
        private PasswordUserRepositoryInterface $passwordUserRepository,
        private OrganizationUserRepositoryInterface $organizationUserRepository,
        private DateUtilsInterface $dateUtils,
        private StringUtilsInterface $stringUtils,
        private PasswordHasherInterface $passwordHasher,
        private CommandBusInterface $commandBus,
        private TerritoryContactRepositoryInterface $territoryContactRepository,
        private MailerInterface $mailer,
        private string $emailSupport,
    ) {
    }

    public function __invoke(RegisterCommand $command): User
    {
        $email = $this->stringUtils->normalizeEmail($command->email);

        $user = $this->userRepository->findOneByEmail($email);
        if ($user instanceof User) {
            throw new UserAlreadyRegisteredException();
        }

        /** @var GetOrCreateOrganizationView $organizationView */
        $organizationView = $this->commandBus->handle(new GetOrCreateOrganizationBySiretCommand($command->organizationSiret));
        $organization = $organizationView->organization;
        $isWhitelisted = $this->territoryContactRepository->isWhitelisted($command->organizationSiret, $email);
        $accountStatus = $isWhitelisted
            ? UserAccountStatusEnum::VALIDATED->value
            : UserAccountStatusEnum::PENDING->value;

        // L'identifiant est généré avant l'envoi du mail au support, qui contient un lien vers la fiche du compte.
        $userUuid = $this->idFactory->make();

        if (!$isWhitelisted) {
            $this->sendNotificationEmailForValidation($command, $userUuid);
        }

        // Pending accounts become owner only once validated (see SetUserAccountStatusCommandHandler).
        $isOwner = $isWhitelisted
            && (!$organizationView->hasOrganizationUsers || 0 === $this->organizationUserRepository->countOwnersByOrganizationUuid($organization->getUuid()));

        $now = $this->dateUtils->getNow();
        $user = (new User($userUuid))
            ->setFullName($command->fullName)
            ->setEmail($email)
            ->setRoles([UserRolesEnum::ROLE_USER->value])
            ->setRegistrationDate($now)
            ->setAccountStatus($accountStatus);

        $passwordUser = new PasswordUser(
            uuid: $this->idFactory->make(),
            password: $this->passwordHasher->hash($command->password),
            user: $user,
        );

        $user->setPasswordUser($passwordUser);

        $organizationUser = (new OrganizationUser($this->idFactory->make()))
            ->setUser($user)
            ->setOrganization($organization)
            ->setIsOwner($isOwner);

        $this->userRepository->add($user);
        $this->passwordUserRepository->add($passwordUser);
        $this->organizationUserRepository->add($organizationUser);

        return $user;
    }

    private function sendNotificationEmailForValidation(RegisterCommand $command, string $userUuid): void
    {
        try {
            $this->mailer->send(new Mail(
                from: $command->email,
                address: $this->emailSupport,
                subject: 'registration.email.new_user_for_registration_notification.subject',
                template: 'email/user/new_user_for_registration_notification.html.twig',
                payload: [
                    'fullName' => $command->fullName,
                    'contactEmail' => $command->email,
                    'userUuid' => $userUuid,
                ],
                subjectParams: ['%email%' => $command->email],
            ));
        } catch (\Exception $e) {
            throw new EmailSendingException('Failed to send feedback by email : ' . $e->getMessage());
        }
    }
}
