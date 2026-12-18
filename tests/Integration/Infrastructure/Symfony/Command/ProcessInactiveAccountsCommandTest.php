<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Symfony\Command;

use App\Domain\User\Enum\TokenTypeEnum;
use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\Token;
use App\Domain\User\User;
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
        $entityManager->flush();

        $commandTester = new CommandTester($container->get(ProcessInactiveAccountsCommand::class));
        $commandTester->execute(['--dry-run' => true]);
        $commandTester->assertCommandIsSuccessful();

        $this->assertNull($container->get(UserRepositoryInterface::class)->findOneByEmail('dry-run@example.com')->getAccountDeletionWarningSentAt());
        $this->assertEmailCount(0);
    }
}
