<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository\User;

use App\Application\StringUtilsInterface;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\User\Enum\UserRolesEnum;
use App\Domain\User\OrganizationUser;
use App\Domain\User\Repository\UserRepositoryInterface;
use App\Domain\User\User;
use App\Domain\User\UserExportView;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

final class UserRepository extends ServiceEntityRepository implements UserRepositoryInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly StringUtilsInterface $stringUtils,
    ) {
        parent::__construct($registry, User::class);
    }

    public function add(User $user): User
    {
        $this->getEntityManager()->persist($user);

        return $user;
    }

    public function remove(User $user): void
    {
        $this->getEntityManager()->remove($user);
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.email = :email')
            ->setParameter('email', $this->stringUtils->normalizeEmail($email))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneByUuid(string $uuid): ?User
    {
        return $this->find($uuid);
    }

    public function countUsers(): int
    {
        return $this->createQueryBuilder('u')
            ->select('count(DISTINCT(u.uuid))')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findAllForStatistics(): array
    {
        return $this->getEntityManager()
            ->getConnection()
            ->fetchAllAssociative(
                'SELECT uuid_generate_v4() AS uuid, u.last_active_at AS last_active_at
                FROM "user" AS u',
            );
    }

    /**
     * @return UserExportView[]
     */
    public function findAllForExport(): array
    {
        return $this->createQueryBuilder('u')
            ->select('NEW ' . UserExportView::class . '(
                u.fullName,
                u.email,
                u.registrationDate,
                u.lastActiveAt,
                u.isVerified,
                o.name
            )')
            ->innerJoin(
                OrganizationUser::class,
                'ou',
                'WITH',
                'ou.user = u.uuid',
            )
            ->innerJoin(
                'ou.organization',
                'o',
            )
            ->getQuery()
            ->getResult()
        ;
    }

    public function findAll(): array
    {
        return $this->createQueryBuilder('u')
            ->getQuery()
            ->getResult();
    }

    public function findAllByRole(string $role): array
    {
        return $this->createQueryBuilder('u')
            ->where('CAST(u.roles AS TEXT) LIKE :roleNeedle')
            ->setParameter('roleNeedle', '%"' . $role . '"%')
            ->getQuery()
            ->getResult();
    }

    public function findUsersToNotifyForInactivity(\DateTimeInterface $registeredBefore): array
    {
        $avoidUsersBeforeDate = new \DateTimeImmutable('2026-08-11');

        return $this->createQueryBuilder('u')
            ->where('u.isVerified = true')
            ->andWhere('u.registrationDate <= :registeredBefore')
            ->andWhere('u.registrationDate > :registeredAfter')
            ->andWhere('u.inactivityEmailSentAt IS NULL')
            ->andWhere('EXISTS (
                SELECT 1
                FROM ' . OrganizationUser::class . ' ou
                WHERE ou.user = u.uuid
            )')
            ->andWhere('NOT EXISTS (
                SELECT 1
                FROM ' . OrganizationUser::class . ' oup
                INNER JOIN ' . RegulationOrderRecord::class . ' ror WITH ror.organization = oup.organization
                WHERE oup.user = u.uuid
                    AND ror.status = :publishedStatus
            )')
            ->setParameter('registeredBefore', $registeredBefore)
            ->setParameter('registeredAfter', $avoidUsersBeforeDate)
            ->setParameter('publishedStatus', RegulationOrderRecordStatusEnum::PUBLISHED->value)
            ->getQuery()
            ->getResult();
    }

    public function findInactiveUsersToWarnBeforeDeletion(\DateTimeInterface $inactiveSince): array
    {
        return $this->createInactiveUsersQueryBuilder(':inactiveSince')
            ->andWhere('u.registrationDate <= :inactiveSince')
            ->andWhere('u.accountDeletionWarningSentAt IS NULL')
            ->setParameter('inactiveSince', $inactiveSince)
            ->getQuery()
            ->getResult();
    }

    public function findInactiveUsersToDelete(\DateTimeInterface $warnedBefore): array
    {
        return $this->createInactiveUsersQueryBuilder('u.accountDeletionWarningSentAt')
            ->andWhere('u.accountDeletionWarningSentAt IS NOT NULL')
            ->andWhere('u.accountDeletionWarningSentAt <= :warnedBefore')
            ->setParameter('warnedBefore', $warnedBefore)
            ->getQuery()
            ->getResult();
    }

    /**
     * Utilisateurs (hors super-administrateurs) sans connexion, activité ni demande de conservation du compte après $since.
     */
    private function createInactiveUsersQueryBuilder(string $since): QueryBuilder
    {
        return $this->createQueryBuilder('u')
            ->where('CAST(u.roles AS TEXT) NOT LIKE :superAdminRoleNeedle')
            ->andWhere(\sprintf('u.lastLoginAt IS NULL OR u.lastLoginAt <= %s', $since))
            ->andWhere(\sprintf('u.lastActiveAt IS NULL OR u.lastActiveAt <= %s', $since))
            ->andWhere(\sprintf('u.accountRetentionConfirmedAt IS NULL OR u.accountRetentionConfirmedAt <= %s', $since))
            ->setParameter('superAdminRoleNeedle', '%"' . UserRolesEnum::ROLE_SUPER_ADMIN->value . '"%');
    }
}
