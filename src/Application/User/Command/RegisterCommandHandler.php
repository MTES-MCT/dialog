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
use Symfony\Contracts\Translation\TranslatorInterface;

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
        private TranslatorInterface $translator,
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

        if (!$isWhitelisted) {
            $this->sendNotificationEmailForValidation($command);
        }

        // Pending accounts become owner only once validated (see SetUserAccountStatusCommandHandler).
        $isOwner = $isWhitelisted
            && (!$organizationView->hasOrganizationUsers || 0 === $this->organizationUserRepository->countOwnersByOrganizationUuid($organization->getUuid()));

        $now = $this->dateUtils->getNow();
        $user = (new User($this->idFactory->make()))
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

    private function sendNotificationEmailForValidation(RegisterCommand $command): void
    {
        try {
            $this->mailer->send(new Mail(
                from: $command->email,
                address: $this->emailSupport,
                subject: $this->translator->trans('registration.email.new_user_for_registration_notification.subject', ['%email%' => $command->email]),
                template: 'email/user/new_user_for_registration_notification.html.twig',
                payload: [
                    'fullName' => $command->fullName,
                    'contactEmail' => $command->email,
                ],
            ));
        } catch (\Exception $e) {
            throw new EmailSendingException('Failed to send feedback by email : ' . $e->getMessage());
        }
    }
}
