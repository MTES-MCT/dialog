<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User\Command;

use App\Application\CommandBusInterface;
use App\Application\DateUtilsInterface;
use App\Application\Exception\EmailSendingException;
use App\Application\IdFactoryInterface;
use App\Application\MailerInterface;
use App\Application\Organization\Command\GetOrCreateOrganizationBySiretCommand;
use App\Application\Organization\View\GetOrCreateOrganizationView;
use App\Application\PasswordHasherInterface;
use App\Application\StringUtilsInterface;
use App\Application\User\Command\RegisterCommand;
use App\Application\User\Command\RegisterCommandHandler;
use App\Domain\Anct\Repository\TerritoryContactRepositoryInterface;
use App\Domain\Mail;
use App\Domain\User\Enum\UserAccountStatusEnum;
use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\Exception\OrganizationNotFoundException;
use App\Domain\User\Exception\UserAlreadyRegisteredException;
use App\Domain\User\Organization;
use App\Domain\User\OrganizationUser;
use App\Domain\User\PasswordUser;
use App\Domain\User\Repository\OrganizationUserRepositoryInterface;
use App\Domain\User\Repository\PasswordUserRepositoryInterface;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RegisterCommandHandlerTest extends TestCase
{
    private MockObject $idFactory;
    private MockObject $passwordHasher;
    private MockObject $userRepository;
    private MockObject $passwordUserRepository;
    private MockObject $organizationUserRepository;
    private MockObject $dateUtils;
    private MockObject $stringUtils;
    private MockObject $commandBus;
    private MockObject $territoryContactRepository;
    private MockObject $mailer;
    private RegisterCommandHandler $handler;
    private RegisterCommand $command;

    public function setUp(): void
    {
        $this->idFactory = $this->createMock(IdFactoryInterface::class);
        $this->passwordHasher = $this->createMock(PasswordHasherInterface::class);
        $this->organizationUserRepository = $this->createMock(OrganizationUserRepositoryInterface::class);
        $this->userRepository = $this->createMock(UserRepositoryInterface::class);
        $this->passwordUserRepository = $this->createMock(PasswordUserRepositoryInterface::class);
        $this->dateUtils = $this->createMock(DateUtilsInterface::class);
        $this->stringUtils = $this->createMock(StringUtilsInterface::class);
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->territoryContactRepository = $this->createMock(TerritoryContactRepositoryInterface::class);
        $this->mailer = $this->createMock(MailerInterface::class);

        $this->handler = new RegisterCommandHandler(
            $this->idFactory,
            $this->userRepository,
            $this->passwordUserRepository,
            $this->organizationUserRepository,
            $this->dateUtils,
            $this->stringUtils,
            $this->passwordHasher,
            $this->commandBus,
            $this->territoryContactRepository,
            $this->mailer,
            'support@dialog.beta.gouv.fr',
        );

        $this->command = new RegisterCommand();
        $this->command->fullName = 'Mathieu MARCHOIS';
        $this->command->email = ' mathieu@fairness.coop ';
        $this->command->password = '12345';
        $this->command->organizationSiret = '82050375300015';

        $this->stringUtils
            ->expects(self::once())
            ->method('normalizeEmail')
            ->with(' mathieu@fairness.coop ')
            ->willReturn('mathieu@fairness.coop');
    }

    public function testRegister(): void
    {
        $organization = $this->createMock(Organization::class);

        $this->userRepository
            ->expects(self::once())
            ->method('findOneByEmail')
            ->with('mathieu@fairness.coop')
            ->willReturn(null);

        $orgView = new GetOrCreateOrganizationView($organization, true);
        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->with(self::callback(function (GetOrCreateOrganizationBySiretCommand $cmd) {
                return $cmd->siret === '82050375300015';
            }))
            ->willReturn($orgView);

        $this->territoryContactRepository
            ->expects(self::once())
            ->method('isWhitelisted')
            ->with('82050375300015', 'mathieu@fairness.coop')
            ->willReturn(false);

        $this->mailer
            ->expects(self::once())
            ->method('send')
            ->with($this->equalTo(new Mail(
                from: ' mathieu@fairness.coop ',
                address: 'support@dialog.beta.gouv.fr',
                subject: 'registration.email.new_user_for_registration_notification.subject',
                template: 'email/user/new_user_for_registration_notification.html.twig',
                payload: [
                    'fullName' => 'Mathieu MARCHOIS',
                    'contactEmail' => ' mathieu@fairness.coop ',
                    'userUuid' => '0de5692b-cab1-494c-804d-765dc14df674',
                ],
                subjectParams: ['%email%' => ' mathieu@fairness.coop '],
            )));

        $this->idFactory
            ->expects(self::exactly(3))
            ->method('make')
            ->willReturn(
                '0de5692b-cab1-494c-804d-765dc14df674',
                '3e4ea113-9f64-4933-a699-0561b8c15622',
                'f40f95eb-a7dd-4232-9f03-2db10f04f37f',
            );

        $date = new \DateTimeImmutable('2024-05-07');
        $this->dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn($date);

        $user = (new User('0de5692b-cab1-494c-804d-765dc14df674'))
            ->setFullName('Mathieu MARCHOIS')
            ->setEmail('mathieu@fairness.coop')
            ->setRegistrationDate($date)
            ->setRoles([UserRolesEnum::ROLE_USER->value])
            ->setAccountStatus(UserAccountStatusEnum::PENDING->value);

        $passwordUser = new PasswordUser('3e4ea113-9f64-4933-a699-0561b8c15622', 'passwordHashed', $user);
        $user->setPasswordUser($passwordUser);

        $this->passwordHasher
            ->expects(self::once())
            ->method('hash')
            ->with('12345')
            ->willReturn('passwordHashed');

        $this->passwordUserRepository
            ->expects(self::once())
            ->method('add')
            ->with($this->equalTo($passwordUser));

        $organizationUser = (new OrganizationUser('f40f95eb-a7dd-4232-9f03-2db10f04f37f'))
            ->setOrganization($organization)
            ->setUser($user);

        $this->organizationUserRepository
            ->expects(self::once())
            ->method('add')
            ->with($this->equalTo($organizationUser));

        $this->userRepository
            ->expects(self::once())
            ->method('add')
            ->with($this->equalTo($user));

        $this->assertEquals(($this->handler)($this->command), $user);
    }

    public function testRegisterWithAnctWhitelistedEmailIsValidated(): void
    {
        $organization = $this->createMock(Organization::class);

        $this->userRepository
            ->expects(self::once())
            ->method('findOneByEmail')
            ->with('mathieu@fairness.coop')
            ->willReturn(null);

        $orgView = new GetOrCreateOrganizationView($organization, true);
        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->willReturn($orgView);

        $this->territoryContactRepository
            ->expects(self::once())
            ->method('isWhitelisted')
            ->with('82050375300015', 'mathieu@fairness.coop')
            ->willReturn(true);

        $this->mailer
            ->expects(self::never())
            ->method('send');

        $this->idFactory
            ->expects(self::exactly(3))
            ->method('make')
            ->willReturn(
                '0de5692b-cab1-494c-804d-765dc14df674',
                '3e4ea113-9f64-4933-a699-0561b8c15622',
                'f40f95eb-a7dd-4232-9f03-2db10f04f37f',
            );

        $date = new \DateTimeImmutable('2024-05-07');
        $this->dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn($date);

        $this->passwordHasher
            ->expects(self::once())
            ->method('hash')
            ->with('12345')
            ->willReturn('passwordHashed');

        $this->userRepository
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(function (User $user) {
                return $user->getAccountStatus() === UserAccountStatusEnum::VALIDATED->value;
            }));

        ($this->handler)($this->command);
    }

    #[DataProvider('provideOwnership')]
    public function testRegisterOwnership(bool $isWhitelisted, bool $hasOrganizationUsers, int $ownersCount, bool $expectedIsOwner): void
    {
        $organization = $this->createMock(Organization::class);
        $organization->method('getUuid')->willReturn('a8439603-40f7-4b1e-8a35-cee9e53b98d4');

        $this->userRepository
            ->expects(self::once())
            ->method('findOneByEmail')
            ->with('mathieu@fairness.coop')
            ->willReturn(null);

        $orgView = new GetOrCreateOrganizationView($organization, $hasOrganizationUsers);
        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->willReturn($orgView);

        $this->territoryContactRepository
            ->method('isWhitelisted')
            ->willReturn($isWhitelisted);

        $this->organizationUserRepository
            ->method('countOwnersByOrganizationUuid')
            ->with('a8439603-40f7-4b1e-8a35-cee9e53b98d4')
            ->willReturn($ownersCount);

        $this->idFactory
            ->expects(self::exactly(3))
            ->method('make')
            ->willReturn(
                '0de5692b-cab1-494c-804d-765dc14df674',
                '3e4ea113-9f64-4933-a699-0561b8c15622',
                'f40f95eb-a7dd-4232-9f03-2db10f04f37f',
            );

        $this->dateUtils
            ->expects(self::once())
            ->method('getNow')
            ->willReturn(new \DateTimeImmutable('2024-05-07'));

        $this->passwordHasher
            ->expects(self::once())
            ->method('hash')
            ->with('12345')
            ->willReturn('passwordHashed');

        $this->organizationUserRepository
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(function (OrganizationUser $orgUser) use ($expectedIsOwner) {
                return $orgUser->isOwner() === $expectedIsOwner;
            }));

        ($this->handler)($this->command);
    }

    public static function provideOwnership(): iterable
    {
        yield 'whitelisted, new organization' => [true, false, 0, true];
        yield 'whitelisted, organization without owner' => [true, true, 0, true];
        yield 'whitelisted, organization with owner' => [true, true, 1, false];
        yield 'pending, new organization' => [false, false, 0, false];
    }

    public function testRegisterPendingWithEmailSendingFailure(): void
    {
        $this->expectException(EmailSendingException::class);

        $organization = $this->createMock(Organization::class);

        $this->userRepository
            ->expects(self::once())
            ->method('findOneByEmail')
            ->willReturn(null);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->willReturn(new GetOrCreateOrganizationView($organization, true));

        $this->territoryContactRepository
            ->expects(self::once())
            ->method('isWhitelisted')
            ->willReturn(false);

        $this->mailer
            ->expects(self::once())
            ->method('send')
            ->willThrowException(new \RuntimeException('SMTP down'));

        $this->userRepository
            ->expects(self::never())
            ->method('add');

        ($this->handler)($this->command);
    }

    public function testRegisterWithBadSiret(): void
    {
        $this->expectException(OrganizationNotFoundException::class);

        $this->userRepository
            ->expects(self::once())
            ->method('findOneByEmail')
            ->with('mathieu@fairness.coop')
            ->willReturn(null);

        $this->commandBus
            ->expects(self::once())
            ->method('handle')
            ->willThrowException(new OrganizationNotFoundException());

        $this->passwordHasher
            ->expects(self::never())
            ->method('hash');

        $this->organizationUserRepository
            ->expects(self::never())
            ->method('add');

        $this->mailer
            ->expects(self::never())
            ->method('send');

        $this->passwordUserRepository
            ->expects(self::never())
            ->method('add');

        $this->idFactory
            ->expects(self::never())
            ->method('make');

        $this->userRepository
            ->expects(self::never())
            ->method('add');

        ($this->handler)($this->command);
    }

    public function testUserAlreadyRegistered(): void
    {
        $this->expectException(UserAlreadyRegisteredException::class);

        $user = $this->createMock(User::class);

        $this->userRepository
            ->expects(self::once())
            ->method('findOneByEmail')
            ->with('mathieu@fairness.coop')
            ->willReturn($user);

        $this->commandBus
            ->expects(self::never())
            ->method('handle');

        $this->passwordUserRepository
            ->expects(self::never())
            ->method('add');

        $this->idFactory
            ->expects(self::never())
            ->method('make');

        $this->userRepository
            ->expects(self::never())
            ->method('add');

        ($this->handler)($this->command);
    }
}
