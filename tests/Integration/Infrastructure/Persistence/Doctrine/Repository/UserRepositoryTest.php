<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine\Repository;

use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\Organization;
use App\Domain\User\OrganizationUser;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\User;
use App\Domain\User\UserExportView;
use App\Infrastructure\Persistence\Doctrine\Fixtures\UserFixture;
use App\Tests\Integration\Infrastructure\Controller\AbstractWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

final class UserRepositoryTest extends AbstractWebTestCase
{
    public function testFindAllForExport(): void
    {
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $result = $userRepository->findAllForExport();

        $this->assertIsArray($result);
        $this->assertGreaterThanOrEqual(2, \count($result));

        foreach ($result as $item) {
            $this->assertInstanceOf(UserExportView::class, $item);
            $this->assertIsString($item->fullName);
            $this->assertIsString($item->email);
            $this->assertNotEmpty($item->fullName);
            $this->assertNotEmpty($item->email);
        }

        $emails = array_map(fn (UserExportView $view) => $view->email, $result);
        $this->assertContains(UserFixture::DEPARTMENT_93_ADMIN_EMAIL, $emails);
        $this->assertContains(UserFixture::DEPARTMENT_93_USER_EMAIL, $emails);
    }

    public function testFindAllByRole(): void
    {
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $emails = array_map(
            fn (User $user) => $user->getEmail(),
            $userRepository->findAllByRole(UserRolesEnum::ROLE_SUPER_ADMIN->value),
        );

        $this->assertContains(UserFixture::DEPARTMENT_93_ADMIN_EMAIL, $emails);
        $this->assertNotContains(UserFixture::DEPARTMENT_93_USER_EMAIL, $emails);
    }

    public function testFindAllForExportReturnsValidEmailFormat(): void
    {
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $result = $userRepository->findAllForExport();

        foreach ($result as $item) {
            $this->assertStringContainsString('@', $item->email);
        }
    }

    public function testFindUsersToNotifyForInactivityExcludesFixtureUsers(): void
    {
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        // Tous les utilisateurs des fixtures sont soit non vérifiés,
        // soit membres d'une organisation ayant publié un arrêté.
        $result = $userRepository->findUsersToNotifyForInactivity(new \DateTimeImmutable('now'));

        $emails = array_map(fn (User $user) => $user->getEmail(), $result);
        $this->assertNotContains(UserFixture::DEPARTMENT_93_USER_EMAIL, $emails);
        $this->assertNotContains(UserFixture::DEPARTMENT_93_ADMIN_EMAIL, $emails);
        $this->assertNotContains(UserFixture::OTHER_ORG_USER_EMAIL, $emails);
    }

    public function testFindUsersToNotifyForInactivity(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        // Organisation sans aucun arrêté publié.
        $organization = (new Organization('11111111-1111-1111-1111-111111111111'))
            ->setName('Org inactive')
            ->setCreatedAt(new \DateTimeImmutable('2020-01-01'));

        $user = (new User('22222222-2222-2222-2222-222222222222'))
            ->setFullName('Inactive USER')
            ->setEmail('inactive@example.com')
            ->setRegistrationDate(new \DateTimeImmutable('2020-01-01'))
            ->setIsVerified();

        $organizationUser = (new OrganizationUser('33333333-3333-3333-3333-333333333333'))
            ->setUser($user)
            ->setOrganization($organization);

        $entityManager->persist($organization);
        $entityManager->persist($user);
        $entityManager->persist($organizationUser);
        $entityManager->flush();

        // Inscrit depuis longtemps : inéligible.
        $result = $userRepository->findUsersToNotifyForInactivity(new \DateTimeImmutable('2020-01-08'));
        $emails = array_map(fn (User $u) => $u->getEmail(), $result);
        $this->assertNotContains('inactive@example.com', $emails);

        // Le mail a déjà été envoyé : exclu.
        $user->setInactivityEmailSentAt(new \DateTimeImmutable('2020-01-08'));
        $entityManager->flush();
        $result = $userRepository->findUsersToNotifyForInactivity(new \DateTimeImmutable('2020-01-08'));
        $emails = array_map(fn (User $u) => $u->getEmail(), $result);
        $this->assertNotContains('inactive@example.com', $emails);
    }

    public function testFindUsersToNotifyForInactivityExcludesRecentRegistrations(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $organization = (new Organization('44444444-4444-4444-4444-444444444444'))
            ->setName('Org récente')
            ->setCreatedAt(new \DateTimeImmutable('2020-01-01'));

        $user = (new User('55555555-5555-5555-5555-555555555555'))
            ->setFullName('Recent USER')
            ->setEmail('recent@example.com')
            ->setRegistrationDate(new \DateTimeImmutable('2020-01-10'))
            ->setIsVerified();

        $organizationUser = (new OrganizationUser('66666666-6666-6666-6666-666666666666'))
            ->setUser($user)
            ->setOrganization($organization);

        $entityManager->persist($organization);
        $entityManager->persist($user);
        $entityManager->persist($organizationUser);
        $entityManager->flush();

        // Le seuil est antérieur à la date d'inscription : non encore éligible.
        $result = $userRepository->findUsersToNotifyForInactivity(new \DateTimeImmutable('2020-01-08'));
        $emails = array_map(fn (User $u) => $u->getEmail(), $result);
        $this->assertNotContains('recent@example.com', $emails);
    }

    public function testFindInactiveUsersToWarnBeforeDeletion(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $makeUser = fn (string $uuid, string $email) => (new User($uuid))
            ->setFullName('Inactive USER')
            ->setEmail($email)
            ->setRoles([UserRolesEnum::ROLE_USER->value])
            ->setRegistrationDate(new \DateTimeImmutable('2019-01-01'));

        $users = [
            $makeUser('a1111111-1111-1111-1111-111111111111', 'never-logged-in@example.com'),
            $makeUser('a2222222-2222-2222-2222-222222222222', 'old-login@example.com')
                ->setLastLoginAt(new \DateTimeImmutable('2019-06-01')),
            $makeUser('a3333333-3333-3333-3333-333333333333', 'recent-login@example.com')
                ->setLastLoginAt(new \DateTimeImmutable('2021-01-01')),
            $makeUser('a4444444-4444-4444-4444-444444444444', 'recent-activity@example.com')
                ->setLastActiveAt(new \DateTimeImmutable('2021-01-01')),
            $makeUser('a5555555-5555-5555-5555-555555555555', 'kept@example.com')
                ->confirmAccountRetention(new \DateTimeImmutable('2021-01-01')),
            $makeUser('a6666666-6666-6666-6666-666666666666', 'already-warned@example.com')
                ->setAccountDeletionWarningSentAt(new \DateTimeImmutable('2020-08-01')),
            $makeUser('a7777777-7777-7777-7777-777777777777', 'admin@example.com')
                ->setRoles([UserRolesEnum::ROLE_SUPER_ADMIN->value]),
            $makeUser('a8888888-8888-8888-8888-888888888888', 'recent-registration@example.com')
                ->setRegistrationDate(new \DateTimeImmutable('2021-01-01')),
        ];

        foreach ($users as $user) {
            $entityManager->persist($user);
        }
        $entityManager->flush();

        $result = $userRepository->findInactiveUsersToWarnBeforeDeletion(new \DateTimeImmutable('2020-07-09'));
        $emails = array_map(fn (User $u) => $u->getEmail(), $result);
        sort($emails);

        $this->assertSame(['never-logged-in@example.com', 'old-login@example.com'], $emails);
    }

    public function testFindInactiveUsersToDelete(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);

        $makeUser = fn (string $uuid, string $email, string $warnedAt) => (new User($uuid))
            ->setFullName('Inactive USER')
            ->setEmail($email)
            ->setRoles([UserRolesEnum::ROLE_USER->value])
            ->setRegistrationDate(new \DateTimeImmutable('2019-01-01'))
            ->setLastLoginAt(new \DateTimeImmutable('2019-06-01'))
            ->setAccountDeletionWarningSentAt(new \DateTimeImmutable($warnedAt));

        $users = [
            $makeUser('b1111111-1111-1111-1111-111111111111', 'to-delete@example.com', '2023-05-01'),
            $makeUser('b2222222-2222-2222-2222-222222222222', 'recently-warned@example.com', '2023-05-20'),
            $makeUser('b3333333-3333-3333-3333-333333333333', 'active-since-warning@example.com', '2023-05-01')
                ->setLastActiveAt(new \DateTimeImmutable('2023-05-15')),
            $makeUser('b4444444-4444-4444-4444-444444444444', 'admin@example.com', '2023-05-01')
                ->setRoles([UserRolesEnum::ROLE_SUPER_ADMIN->value]),
        ];

        foreach ($users as $user) {
            $entityManager->persist($user);
        }
        $entityManager->flush();

        $result = $userRepository->findInactiveUsersToDelete(new \DateTimeImmutable('2023-05-09'));
        $emails = array_map(fn (User $u) => $u->getEmail(), $result);

        $this->assertSame(['to-delete@example.com'], $emails);
    }
}
