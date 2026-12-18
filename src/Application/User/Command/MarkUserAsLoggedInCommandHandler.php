<?php

declare(strict_types=1);

namespace App\Application\User\Command;

use App\Application\DateUtilsInterface;
use App\Domain\User\Repository\UserRepositoryInterface;

final readonly class MarkUserAsLoggedInCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private DateUtilsInterface $dateUtils,
    ) {
    }

    public function __invoke(MarkUserAsLoggedInCommand $command): void
    {
        $this->userRepository
            ->findOneByUuid($command->userUuid)
            ?->markAsLoggedIn($this->dateUtils->getNow());
    }
}
