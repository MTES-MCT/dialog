<?php

declare(strict_types=1);

namespace App\Domain\User\Repository;

use App\Domain\User\User;

interface UserRepositoryInterface
{
    public function findOneByEmail(string $email): ?User;

    public function findOneByUuid(string $uuid): ?User;

    public function countUsers(): int;

    public function add(User $user): User;

    public function remove(User $user): void;

    public function findAllForStatistics(): array;

    public function findAllForExport(): array;

    public function findAll(): array;

    /**
     * Retourne tous les utilisateurs possédant le rôle donné (présent dans le tableau `roles`).
     *
     * @return User[]
     */
    public function findAllByRole(string $role): array;

    /**
     * Retourne les utilisateurs à notifier de leur inactivité : comptes vérifiés,
     * inscrits avant $registeredBefore, n'ayant pas encore reçu le mail d'inactivité,
     * membres d'au moins une organisation, et dont aucune organisation n'a publié d'arrêté.
     *
     * @return User[]
     */
    public function findUsersToNotifyForInactivity(\DateTimeInterface $registeredBefore): array;

    /**
     * Retourne les utilisateurs à avertir de la suppression prochaine de leur compte :
     * aucune connexion, activité ou demande de conservation du compte depuis $inactiveSince,
     * hors super-administrateurs et utilisateurs déjà avertis.
     *
     * @return User[]
     */
    public function findInactiveUsersToWarnBeforeDeletion(\DateTimeInterface $inactiveSince): array;

    /**
     * Retourne les utilisateurs avertis avant $warnedBefore, n'ayant donné aucun signe d'activité depuis.
     *
     * @return User[]
     */
    public function findInactiveUsersToDelete(\DateTimeInterface $warnedBefore): array;
}
