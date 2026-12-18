<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\User\Enum\UserAccountStatusEnum;

class User
{
    private string $fullName;
    private string $email;
    private array $roles = [];
    private \DateTimeInterface $registrationDate;
    private ?\DateTimeInterface $lastActiveAt = null;
    private ?\DateTimeInterface $inactivityEmailSentAt = null;
    private ?\DateTimeInterface $lastLoginAt = null;
    private ?\DateTimeInterface $accountDeletionWarningSentAt = null;
    private ?\DateTimeInterface $accountRetentionConfirmedAt = null;
    private ?string $emailAuthCode = null;
    private ?\DateTimeInterface $emailAuthCodeExpiresAt = null;
    private ?PasswordUser $passwordUser = null;
    private ?ProConnectUser $proConnectUser = null;
    private bool $isVerified = false;
    private string $accountStatus = UserAccountStatusEnum::PENDING->value;

    public function __construct(
        private string $uuid,
    ) {
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getFullName(): string
    {
        return $this->fullName;
    }

    public function setFullName(string $fullName): self
    {
        $this->fullName = $fullName;

        return $this;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = $email;

        return $this;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function setRoles(array $roles): self
    {
        $this->roles = array_values($roles);

        return $this;
    }

    public function getRegistrationDate(): \DateTimeInterface
    {
        return $this->registrationDate;
    }

    public function setRegistrationDate(\DateTimeInterface $date): self
    {
        $this->registrationDate = $date;

        return $this;
    }

    public function getLastActiveAt(): ?\DateTimeInterface
    {
        return $this->lastActiveAt;
    }

    public function setLastActiveAt(\DateTimeInterface $date): self
    {
        $this->lastActiveAt = $date;

        return $this;
    }

    public function getInactivityEmailSentAt(): ?\DateTimeInterface
    {
        return $this->inactivityEmailSentAt;
    }

    public function setInactivityEmailSentAt(?\DateTimeInterface $date): self
    {
        $this->inactivityEmailSentAt = $date;

        return $this;
    }

    public function getLastLoginAt(): ?\DateTimeInterface
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(?\DateTimeInterface $date): self
    {
        $this->lastLoginAt = $date;

        return $this;
    }

    public function getAccountDeletionWarningSentAt(): ?\DateTimeInterface
    {
        return $this->accountDeletionWarningSentAt;
    }

    public function setAccountDeletionWarningSentAt(?\DateTimeInterface $date): self
    {
        $this->accountDeletionWarningSentAt = $date;

        return $this;
    }

    public function getAccountRetentionConfirmedAt(): ?\DateTimeInterface
    {
        return $this->accountRetentionConfirmedAt;
    }

    /**
     * Une connexion annule toute suppression de compte programmée pour inactivité.
     */
    public function markAsLoggedIn(\DateTimeInterface $date): self
    {
        $this->lastLoginAt = $date;
        $this->accountDeletionWarningSentAt = null;

        return $this;
    }

    /**
     * L'utilisateur a demandé à conserver son compte suite au mail d'avertissement de suppression.
     */
    public function confirmAccountRetention(\DateTimeInterface $date): self
    {
        $this->accountRetentionConfirmedAt = $date;
        $this->accountDeletionWarningSentAt = null;

        return $this;
    }

    public function getEmailAuthCode(): ?string
    {
        return $this->emailAuthCode;
    }

    public function setEmailAuthCode(?string $emailAuthCode): self
    {
        $this->emailAuthCode = $emailAuthCode;

        return $this;
    }

    public function getEmailAuthCodeExpiresAt(): ?\DateTimeInterface
    {
        return $this->emailAuthCodeExpiresAt;
    }

    public function setEmailAuthCodeExpiresAt(?\DateTimeInterface $emailAuthCodeExpiresAt): self
    {
        $this->emailAuthCodeExpiresAt = $emailAuthCodeExpiresAt;

        return $this;
    }

    public function getProConnectUser(): ?ProConnectUser
    {
        return $this->proConnectUser;
    }

    public function setPasswordUser(PasswordUser $passwordUser): self
    {
        $this->passwordUser = $passwordUser;

        return $this;
    }

    public function setProConnectUser(ProConnectUser $proConnectUser): self
    {
        $this->proConnectUser = $proConnectUser;

        return $this;
    }

    public function getPasswordUser(): ?PasswordUser
    {
        return $this->passwordUser;
    }

    public function isVerified(): bool
    {
        return $this->isVerified;
    }

    public function setIsVerified(bool $isVerified = true): self
    {
        $this->isVerified = $isVerified;

        return $this;
    }

    public function getAccountStatus(): string
    {
        return $this->accountStatus;
    }

    public function setAccountStatus(string $accountStatus): self
    {
        $this->accountStatus = $accountStatus;

        return $this;
    }

    public function isValidated(): bool
    {
        return $this->accountStatus === UserAccountStatusEnum::VALIDATED->value;
    }

    public function __toString(): string
    {
        return \sprintf('%s (%s)', $this->fullName, $this->email);
    }
}
