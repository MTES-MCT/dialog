<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Symfony\Command;

use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\Organization;
use App\Domain\User\OrganizationUser;
use App\Domain\User\PasswordUser;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\Token;
use App\Domain\User\User;
use App\Infrastructure\Persistence\Doctrine\Fixtures\OrganizationFixture;
use App\Infrastructure\Symfony\Command\ProcessInactiveAccountsCommand;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ProcessInactiveAccountsCommandTest extends KernelTestCase
{
    private function createUser(string $uuid, string $email): User
    {
        return (new User($uuid))
            ->setFullName('Inactive USER')
            ->setEmail($email)
            ->setRoles([UserRolesEnum::ROLE_USER->value])
            ->setRegistrationDate(new \DateTimeImmutable('2019-01-01'))
            ->setLastLoginAt(new \DateTimeImmutable('2019-06-01'));
    }

    public function testExecute(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        // La date courante est fixée au 09/06/2023 en environnement de test.
        $entityManager->persist($this->createUser('c1111111-1111-1111-1111-111111111111', 'to-warn@example.com'));
        $entityManager->persist(
            $this->createUser('c2222222-2222-2222-2222-222222222222', 'to-delete@example.com')
                ->setAccountDeletionWarningSentAt(new \DateTimeImmutable('2023-05-01')),
        );
        $entityManager->flush();
        $entityManager->clear();

        $commandTester = new CommandTester($container->get(ProcessInactiveAccountsCommand::class));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        $this->assertStringContainsString('1 compte(s) supprimé(s), 1 utilisateur(s) averti(s).', $commandTester->getDisplay());

        $userRepository = $container->get(UserRepositoryInterface::class);
        $this->assertNull($userRepository->findOneByEmail('to-delete@example.com'));

        $warnedUser = $userRepository->findOneByEmail('to-warn@example.com');
        $this->assertEquals(new \DateTimeImmutable('2023-06-09'), $warnedUser->getAccountDeletionWarningSentAt());

        $token = $entityManager->getRepository(Token::class)->findOneBy(['user' => $warnedUser, 'type' => TokenTypeEnum::KEEP_ACCOUNT->value]);
        $this->assertEquals(new \DateTimeImmutable('2023-07-09'), $token->getExpirationDate());

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertEmailAddressContains($email, 'To', 'to-warn@example.com');
        $this->assertEmailHtmlBodyContains($email, 'seront supprimés le 09/07/2023');
        $this->assertEmailHtmlBodyContains($email, '/account/' . $token->getToken() . '/keep');

        // Une seconde exécution n'avertit pas de nouveau l'utilisateur.
        $commandTester->execute([]);
        $this->assertStringContainsString('0 compte(s) supprimé(s), 0 utilisateur(s) averti(s).', $commandTester->getDisplay());
    }

    public function testDryRun(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($this->createUser('c3333333-3333-3333-3333-333333333333', 'dry-run@example.com'));
        $entityManager->persist(
            $this->createUser('c4444444-4444-4444-4444-444444444444', 'dry-run-delete@example.com')
                ->setAccountDeletionWarningSentAt(new \DateTimeImmutable('2023-05-01')),
        );
        $entityManager->flush();

        $commandTester = new CommandTester($container->get(ProcessInactiveAccountsCommand::class));
        $commandTester->execute(['--dry-run' => true]);
        $commandTester->assertCommandIsSuccessful();

        $display = $commandTester->getDisplay();
        $this->assertStringContainsString('Compte supprimé : dry-run-delete@example.com', $display);
        $this->assertStringContainsString('Avertissement de suppression envoyé à dry-run@example.com', $display);
        $this->assertStringContainsString('1 compte(s) supprimé(s), 1 utilisateur(s) averti(s).', $display);

        $userRepository = $container->get(UserRepositoryInterface::class);
        $this->assertNull($userRepository->findOneByEmail('dry-run@example.com')->getAccountDeletionWarningSentAt());
        $this->assertNotNull($userRepository->findOneByEmail('dry-run-delete@example.com'));
        $this->assertCount(0, $entityManager->getRepository(Token::class)->findBy(['type' => TokenTypeEnum::KEEP_ACCOUNT->value, 'user' => 'c3333333-3333-3333-3333-333333333333']));
        $this->assertEmailCount(0);
    }

    public function testDeleteUserWithRelatedData(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        $user = $this->createUser('c5555555-5555-5555-5555-555555555555', 'with-relations@example.com')
            ->setAccountDeletionWarningSentAt(new \DateTimeImmutable('2023-05-01'));
        $organization = $entityManager->getReference(Organization::class, OrganizationFixture::SEINE_SAINT_DENIS_ID);
        $entityManager->persist($user);
        $entityManager->persist(new PasswordUser('c5555555-0000-0000-0000-000000000001', 'password', $user));
        $entityManager->persist(
            (new OrganizationUser('c5555555-0000-0000-0000-000000000002'))
                ->setUser($user)
                ->setOrganization($organization),
        );
        $entityManager->persist(new Token(
            'c5555555-0000-0000-0000-000000000003',
            'relatedKeepAccountToken',
            TokenTypeEnum::KEEP_ACCOUNT->value,
            $user,
            new \DateTimeImmutable('2023-05-01'),
            new \DateTimeImmutable('2023-06-01'),
        ));
        $entityManager->flush();
        $entityManager->clear();

        $commandTester = new CommandTester($container->get(ProcessInactiveAccountsCommand::class));
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Compte supprimé : with-relations@example.com', $commandTester->getDisplay());

        $entityManager->clear();
        $this->assertNull($entityManager->find(User::class, 'c5555555-5555-5555-5555-555555555555'));
        $this->assertNull($entityManager->find(PasswordUser::class, 'c5555555-0000-0000-0000-000000000001'));
        $this->assertNull($entityManager->find(OrganizationUser::class, 'c5555555-0000-0000-0000-000000000002'));
        $this->assertNull($entityManager->find(Token::class, 'c5555555-0000-0000-0000-000000000003'));
        // L'organisation n'est pas supprimée avec l'utilisateur.
        $this->assertNotNull($entityManager->find(Organization::class, OrganizationFixture::SEINE_SAINT_DENIS_ID));
    }
}
